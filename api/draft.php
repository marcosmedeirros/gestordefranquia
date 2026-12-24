<?php
/**
 * API de Draft
 * Gerencia sessões de draft, ordem de picks e seleções
 */

require_once __DIR__ . '/../backend/auth.php';
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/helpers.php';
require_once __DIR__ . '/../backend/push.php';
// Quem escolhe em cada vaga: dono da pick + swap. Ver backend/draft_swaps.php.
require_once __DIR__ . '/../backend/draft_swaps.php';
// Proteção de pick: quem caiu na faixa protegida não passa (só ELITE).
require_once __DIR__ . '/../backend/pick_protection.php';
// O pool que sobra no fim do draft vai pra Free Agency.
require_once __DIR__ . '/../backend/draft_fa.php';
require_once __DIR__ . '/../backend/picks_usadas.php';  // pick escolhida cancela troca pendente
require_once __DIR__ . '/../backend/loteria_grupos.php';
/* A COLUNA `notas` TEM QUE EXISTIR ANTES DAS CONSULTAS.
   Os SELECTs deste arquivo passaram a pedir dp.notas (as letrinhas da classe),
   e quem cria a coluna é draftCsvGarantirColunas() — chamada só pelo
   importador de classe. Em produção o importador ainda não tinha rodado, então
   a coluna não existia e TODA consulta do draft morria com "Unknown column
   'dp.notas'": a tela do draft inteira caiu em 1054. Garantir aqui é o mesmo
   padrão do punicaoGarantirEsquema, e é idempotente. */
require_once __DIR__ . '/../backend/draft_class_csv.php';

header('Content-Type: application/json');

/* A SIMULAÇÃO DA LOTERIA É A ÚNICA COISA AQUI QUE DISPENSA LOGIN.
   Ela não escreve nada e não lê nada de ninguém: monta um sorteio a partir
   da classificação da temporada e devolve o resultado pra tela de ensaio,
   que existe pra explicar o modelo a quem ainda vai entrar na liga. O que
   ela mostra é o mesmo que a liga anuncia no comunicado.

   Qualquer outra ação continua exigindo sessão — inclusive sortear e
   aplicar a ordem ao draft de verdade. */
$corpoBruto = file_get_contents('php://input');
$dadosPrevios = $corpoBruto ? json_decode($corpoBruto, true) : null;
$ehSimulacaoLoteria = is_array($dadosPrevios)
    && ($dadosPrevios['action'] ?? '') === 'run_lottery'
    && !empty($dadosPrevios['simulacao']);

if (!$ehSimulacaoLoteria) {
    try {
        requireAuth();
    } catch (Exception $e) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Não autorizado']);
        exit;
    }
}

$user = getUserSession() ?: ['id' => 0, 'user_type' => 'visitante'];
$pdo = db();
ensurePlayerRestrictionColumns($pdo);
try { $pdo->exec("ALTER TABLE draft_sessions ADD COLUMN current_pick_started_at DATETIME NULL"); } catch (Exception $e) {}
try { $pdo->exec("ALTER TABLE draft_pool ADD COLUMN pick_hint INT NULL"); } catch (Exception $e) {}
// A coluna das letrinhas, pelo mesmo motivo da de cima: os SELECTs deste
// arquivo pedem dp.notas. @see backend/draft_class_csv.php
draftCsvGarantirColunas($pdo);
// Relógio da 1ª rodada, agendado pelo admin — antes desse horário (ou se nunca definido),
// autopick continua só o de 30min/fila de sempre; depois dele, vira o prazo curto + fallback pela
// ordem geral (ver ensureRound2DeadlineSet acima pro mesmo padrão aplicado à 2ª rodada).
try { $pdo->exec("ALTER TABLE draft_sessions ADD COLUMN round1_clock_start_at DATETIME NULL"); } catch (Exception $e) {}
// 2ª rodada: mock por pick (substitui o antigo sistema de "ofertas" draft_round2_offers,
// que nunca era resolvido de verdade — ver ensureRound2DeadlineSet/resolveRound2MocksIfDue).
try { $pdo->exec("ALTER TABLE draft_sessions ADD COLUMN round2_mock_deadline DATETIME NULL"); } catch (Exception $e) {}
$pdo->exec("CREATE TABLE IF NOT EXISTS draft_round2_mocks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    draft_order_id INT NOT NULL,
    team_id INT NOT NULL,
    player_id INT NOT NULL,
    preferencia TINYINT NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    -- (vaga, preferência), e não só (vaga): são várias escolhas por pick.
    UNIQUE KEY uniq_r2mock_pref (draft_order_id, preferencia),
    FOREIGN KEY (draft_order_id) REFERENCES draft_order(id) ON DELETE CASCADE,
    FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE,
    FOREIGN KEY (player_id) REFERENCES draft_pool(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

/*
 * ATÉ TRÊS ESCOLHAS POR VAGA, em ordem de preferência.
 *
 * A resolução é por ordem de pick: quem tem a 31 leva antes de quem tem a 34.
 * Com uma escolha só, perder o jogador pra uma pick anterior significava
 * ficar sem ninguém — a pick simplesmente evaporava. Com três, o sistema
 * desce pra segunda e a terceira.
 *
 * A chave única sai de (vaga) e vira (vaga, preferência): a mesma vaga passa a
 * ter três linhas. Em base que já tinha a chave antiga, ela precisa cair
 * primeiro, senão a segunda preferência bate nela.
 */
const ROUND2_PREFERENCIAS = 5;
try {
    if (!$pdo->query("SHOW COLUMNS FROM draft_round2_mocks LIKE 'preferencia'")->fetch()) {
        $pdo->exec("ALTER TABLE draft_round2_mocks ADD COLUMN preferencia TINYINT NOT NULL DEFAULT 1");
    }
    /*
     * A CHAVE ANTIGA TEM QUE CAIR, e a checagem é dela — não da coluna.
     *
     * Eu tinha posto o DROP dentro do `if (!coluna)`, junto do ALTER que a
     * cria. Numa base onde a coluna nasceu com o CREATE TABLE, ou onde o
     * primeiro DROP falhou, o `uniq_r2mock_pick (draft_order_id)` sobrevivia —
     * e aí as três preferências colidiam nele: os INSERTs viravam UPDATE da
     * mesma linha e só a última ficava. Foi o que aconteceu no teste: escolhi
     * três e o banco guardou uma.
     */
    $temAntiga = $pdo->query("SHOW INDEX FROM draft_round2_mocks WHERE Key_name = 'uniq_r2mock_pick'")->fetch();
    if ($temAntiga) $pdo->exec("ALTER TABLE draft_round2_mocks DROP INDEX uniq_r2mock_pick");

    $temNova = $pdo->query("SHOW INDEX FROM draft_round2_mocks WHERE Key_name = 'uniq_r2mock_pref'")->fetch();
    if (!$temNova) {
        $pdo->exec("ALTER TABLE draft_round2_mocks ADD UNIQUE KEY uniq_r2mock_pref (draft_order_id, preferencia)");
    }
} catch (Exception $e) { error_log('[draft/r2 preferencia] ' . $e->getMessage()); }
$method = $_SERVER['REQUEST_METHOD'];

// Buscar time do usuário
$stmtTeam = $pdo->prepare('SELECT id, league FROM teams WHERE user_id = ? LIMIT 1');
$stmtTeam->execute([$user['id']]);
$team = $stmtTeam->fetch();

/**
 * Onde mora a cerimônia enquanto ela acontece.
 *
 * Uma linha por sessão de draft: a ordem que saiu do sorteio e as escolhas
 * já reveladas. Some do caminho do draft de propósito — aplicar a ordem
 * continua sendo o "Confirmar". Isto aqui é só o que está no ar.
 */
function garantirTabelaTransmissao(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS lottery_broadcast (
        draft_session_id INT NOT NULL PRIMARY KEY,
        league VARCHAR(20) NOT NULL,
        ordem LONGTEXT NOT NULL,
        ajustes LONGTEXT NULL,
        reveladas VARCHAR(255) NOT NULL DEFAULT '',
        atualizado_em DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// Admin global (user_type='admin') OU admin da liga via league_admins — mesmo critério
// usado em drafts.php (a página) e em api/leilao.php e api/market.php.
$isAdmin = !empty($user['id']) && hasAdminAccess($pdo, (int)$user['id']);

// Função utilitária: compacta posições (1..N) em todas as rodadas, mantendo ordem atual
function recalculateOrderPositions(PDO $pdo, int $draftSessionId): void {
    $stmtRounds = $pdo->prepare('SELECT total_rounds FROM draft_sessions WHERE id = ?');
    $stmtRounds->execute([$draftSessionId]);
    $totalRounds = (int)($stmtRounds->fetchColumn() ?: 0);
    if ($totalRounds < 1) return;

    for ($round = 1; $round <= $totalRounds; $round++) {
        $stmt = $pdo->prepare('SELECT id FROM draft_order WHERE draft_session_id = ? AND round = ? ORDER BY pick_position ASC, id ASC');
        $stmt->execute([$draftSessionId, $round]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $pos = 1;
        foreach ($rows as $row) {
            $pdo->prepare('UPDATE draft_order SET pick_position = ? WHERE id = ?')->execute([$pos, $row['id']]);
            $pos++;
        }
    }
}

// Notifica o próximo time que é a vez dele
function notifyNextPick(PDO $pdo, int $teamId, int $round, int $pickPosition): void {
    $stmt = $pdo->prepare('SELECT u.id FROM teams t JOIN users u ON t.user_id = u.id WHERE t.id = ? LIMIT 1');
    $stmt->execute([$teamId]);
    $userId = (int)($stmt->fetchColumn() ?: 0);
    if (!$userId) return;

    sendPushToUser($pdo, $userId, [
        'title'      => '🏀 É a sua vez no Draft!',
        'body'       => "Rodada {$round} · Pick #{$pickPosition} — Você tem 30 min para escolher.",
        'url'        => '/drafts.php',
        'primaryKey' => 'draft_pick_' . $teamId . '_' . $round . '_' . $pickPosition,
    ], 'draft');
}

// Na primeira vez que a sessão chega na rodada 2, liga o relógio de 20min (idempotente —
// só seta se ainda for NULL). Sem cron nesse projeto: essa função é chamada oportunisticamente
// no topo das ações de round2, igual o padrão já usado em resolverLeiloesExpirados (api/leilao.php).
function ensureRound2DeadlineSet(PDO $pdo, int $draftSessionId): void {
    $stmt = $pdo->prepare('SELECT current_round, round2_mock_deadline FROM draft_sessions WHERE id = ? AND status = "in_progress"');
    $stmt->execute([$draftSessionId]);
    $session = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$session || (int)$session['current_round'] !== 2) return;

    if (empty($session['round2_mock_deadline'])) {
        $pdo->prepare('UPDATE draft_sessions SET round2_mock_deadline = DATE_ADD(NOW(), INTERVAL 20 MINUTE) WHERE id = ?')
            ->execute([$draftSessionId]);
        // O deadline nasce uma vez só, e é exatamente quando a rodada 2 abre:
        // é aqui que a fila da rodada 1 se transforma nas preferências dela.
        herdarFilaDaRodada1($pdo, $draftSessionId);
        return;
    }

    /* E CONTINUA HERDANDO ENQUANTO O PRAZO CORRE.
       A herança acontecia uma vez só, no instante em que a rodada 2 abria.
       Quem montasse ou mexesse na fila da rodada 1 depois disso — que é o que
       a maioria faz, porque é a lista que já estava na tela — não levava nada
       pra rodada 2: a vaga ficava vazia e a pick evaporava.

       Agora roda de novo a cada toque nas ações da rodada 2, e só preenche
       vaga que ainda está SEM NENHUMA preferência. Assim quem montou depois é
       atendido, e quem apagou uma preferência de propósito não a vê voltar. */
    if (strtotime((string)$session['round2_mock_deadline']) > time()) {
        herdarFilaDaRodada1($pdo, $draftSessionId, true);
    }
}

/**
 * A FILA DA RODADA 1 VIRA O MOCK DA RODADA 2.
 *
 * Quem deixou o mock ligado listou os jogadores que queria, na ordem. Quase
 * sempre sobra gente dessa lista quando a primeira rodada acaba — o alvo saiu
 * antes, ou a pick veio tarde. Essa fila morria ali, e o GM tinha que
 * remontar tudo dentro dos 20 minutos da rodada 2: quem não estava na frente
 * do celular perdia a vaga.
 *
 * Agora, no instante em que a rodada 2 abre, quem ainda está livre na fila
 * entra como preferência das vagas daquele time, na mesma ordem que ele deu.
 *
 * Três cuidados:
 *  - só entra quem tem o mock ATIVO (draft_mock_settings.is_active);
 *  - não sobrescreve nada: se o GM já tinha deixado preferência pra vaga, a
 *    dele manda, e a fila preenche só o que sobrou até o limite;
 *  - cada vaga herda a fila inteira, a partir do topo. Repetir o mesmo jogador
 *    em duas vagas do time não gasta duas escolhas: na resolução, a vaga que
 *    escolhe primeiro leva ele e a outra desce pra próxima preferência. Era
 *    aqui que estava o furo — a primeira vaga comia a fila toda e a segunda
 *    pick de 2ª rodada do mesmo time ficava sem nada.
 */
function herdarFilaDaRodada1(PDO $pdo, int $draftSessionId, bool $soVagasVazias = false): void
{
    try {
        // As vagas de rodada 2 ainda em aberto, por time, na ordem em que
        // escolhem.
        $st = $pdo->prepare('SELECT id, team_id FROM draft_order
                              WHERE draft_session_id = ? AND round = 2 AND picked_player_id IS NULL
                           ORDER BY pick_position ASC');
        $st->execute([$draftSessionId]);
        $vagasPorTime = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $vagasPorTime[(int)$v['team_id']][] = (int)$v['id'];
        }
        if (!$vagasPorTime) return;

        // A fila de quem deixou o mock ligado, só com quem ainda está no pool.
        $stF = $pdo->prepare('SELECT f.team_id, f.player_id
                                FROM draft_mock_queue f
                                JOIN draft_mock_settings s
                                  ON s.team_id = f.team_id AND s.draft_session_id = f.draft_session_id
                                JOIN draft_pool p ON p.id = f.player_id
                               WHERE f.draft_session_id = ?
                                 AND s.is_active = 1
                                 AND p.draft_status = "available"
                            ORDER BY f.team_id, f.priority ASC, f.id ASC');
        $stF->execute([$draftSessionId]);
        $fila = [];
        foreach ($stF->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $fila[(int)$f['team_id']][] = (int)$f['player_id'];
        }
        if (!$fila) return;

        $stExistentes = $pdo->prepare('SELECT draft_order_id, player_id, preferencia
                                         FROM draft_round2_mocks WHERE draft_order_id = ?');
        // team_id é NOT NULL na tabela: sem ele o INSERT falha inteiro.
        $insere = $pdo->prepare('INSERT IGNORE INTO draft_round2_mocks (draft_order_id, team_id, player_id, preferencia)
                                 VALUES (?, ?, ?, ?)');
        $herdadas = 0;

        foreach ($vagasPorTime as $teamId => $vagas) {
            $daFila = $fila[$teamId] ?? [];
            if (!$daFila) continue;
            foreach ($vagas as $vagaId) {
                $jaUsados = [];   // por vaga: dentro de uma vaga ninguém se repete
                $stExistentes->execute([$vagaId]);
                $atuais = $stExistentes->fetchAll(PDO::FETCH_ASSOC);
                foreach ($atuais as $a) $jaUsados[(int)$a['player_id']] = true;

                /* No modo oportunista, vaga que JA TEM preferencia nao e
                   tocada. E o que separa "o GM montou a fila depois e a vaga
                   continua vazia" de "o GM apagou uma preferencia herdada de
                   proposito": no segundo caso sobrou alguma, e trazer a
                   apagada de volta seria desfazer a decisao dele. */
                if ($soVagasVazias && $atuais) continue;

                $ocupadas = array_map(fn($a) => (int)$a['preferencia'], $atuais);
                for ($pref = 1; $pref <= ROUND2_PREFERENCIAS; $pref++) {
                    if (in_array($pref, $ocupadas, true)) continue;   // o GM já pôs alguém aqui
                    $candidato = null;
                    foreach ($daFila as $p) {
                        if (!isset($jaUsados[$p])) { $candidato = $p; break; }
                    }
                    if ($candidato === null) break;                    // a fila acabou
                    $insere->execute([$vagaId, (int)$teamId, $candidato, $pref]);
                    if ($insere->rowCount() > 0) { $herdadas++; $jaUsados[$candidato] = true; }
                }
            }
        }
        if ($herdadas > 0) {
            error_log("[draft/r2] sessão {$draftSessionId}: {$herdadas} preferência(s) herdadas da fila da rodada 1");
        }
    } catch (Throwable $e) {
        // Herdar é conveniência: se falhar, a rodada 2 abre do mesmo jeito e
        // o GM monta o mock à mão, como antes.
        error_log('[draft/r2] herdar fila: ' . $e->getMessage());
    }
}

// Resolve os mocks da rodada 2 quando o prazo vence (ou na hora, se $force — botão "Resolver
// agora" do admin). Processa as picks em ordem de pick_position: quem tem a pick mais alta e
// mandou mock leva o jogador, se ele ainda estiver disponível (não levado por uma pick anterior
// nessa mesma passada). Pick sem mock, ou cujo jogador já foi levado, fica em aberto — o admin
// preenche depois pelo "Preencher pick passada", igual já é feito hoje. No final, o draft é
// marcado concluído (rodada 2 é sempre a última).
/**
 * ── FECHAR A 2ª RODADA ANTES DA HORA TEM PREÇO, E ELE PRECISA ESTAR À VISTA
 *
 * Aconteceu duas vezes. Na primeira (NEXT) alguém clicou em "Finalizar draft"
 * faltando 12 minutos e as 29 preferências de 11 times foram ignoradas — daí
 * o `force` passar a resolver em vez de só encerrar. Em 09/10/2026 aconteceu
 * de novo na ELITE: o prazo era 15:01, alguém fechou às 14:46, e 18 das 32
 * picks ficaram vazias. Dezesseis eram de times que ainda não tinham montado
 * mock nenhum e tinham mais quinze minutos pra isso.
 *
 * O botão não estava errado — ele existe pra isso. Errada era a pergunta:
 * "Finalizar o draft agora?" não conta que o relógio ainda está correndo nem
 * quantas picks morrem no clique. Quem responde "sim" a essa pergunta está
 * respondendo outra.
 *
 * Então o servidor passa a recusar o fechamento antecipado até que venha uma
 * confirmação que SÓ PODE SER DADA depois de ver o estrago. A trava é aqui, e
 * não na tela, porque são dois botões em dois arquivos ("Finalizar draft" e
 * "Resolver rodada 2") e só o servidor vê os dois.
 *
 * @return array|null null quando pode seguir; os números do estrago quando não
 */
function draftRound2Antecipado(PDO $pdo, int $draftSessionId): ?array
{
    $st = $pdo->prepare('SELECT round2_mock_deadline, current_round, status
                           FROM draft_sessions WHERE id = ?');
    $st->execute([$draftSessionId]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s || (int)$s['current_round'] !== 2 || $s['status'] !== 'in_progress') return null;
    if (empty($s['round2_mock_deadline'])) return null;

    $falta = strtotime((string)$s['round2_mock_deadline']) - time();
    if ($falta <= 0) return null;                  // o prazo já venceu: segue

    /* Vaga em aberto que não tem UMA preferência sequer é pick que morre no
       clique — é esse o número que decide se vale fechar agora. */
    $st = $pdo->prepare('SELECT COUNT(*) FROM draft_order o
                          WHERE o.draft_session_id = ? AND o.round = 2
                            AND o.picked_player_id IS NULL
                            AND NOT EXISTS (SELECT 1 FROM draft_round2_mocks m
                                             WHERE m.draft_order_id = o.id)');
    $st->execute([$draftSessionId]);
    $semMock = (int)$st->fetchColumn();

    $st = $pdo->prepare('SELECT COUNT(*) FROM draft_order
                          WHERE draft_session_id = ? AND round = 2 AND picked_player_id IS NULL');
    $st->execute([$draftSessionId]);
    $emAberto = (int)$st->fetchColumn();

    return [
        'faltam_min'   => (int)ceil($falta / 60),
        'prazo'        => date('H:i', strtotime((string)$s['round2_mock_deadline'])),
        'em_aberto'    => $emAberto,
        'sem_mock'     => $semMock,
    ];
}

function resolveRound2MocksIfDue(PDO $pdo, int $draftSessionId, bool $force = false): void {
    // Conferência barata, sem trava: quase toda chamada sai aqui.
    $stmt = $pdo->prepare('SELECT * FROM draft_sessions WHERE id = ? AND status = "in_progress"');
    $stmt->execute([$draftSessionId]);
    $session = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$session || (int)$session['current_round'] !== 2) return;
    if (!$force) {
        if (empty($session['round2_mock_deadline'])) return;
        if (strtotime($session['round2_mock_deadline']) > time()) return;
    }

    /* UMA RESOLUÇÃO POR VEZ (NEXT, 16/09/2026).
       Esta função roda em qualquer tela aberta quando o prazo vence. Três
       aberturas no mesmo segundo leram as mesmas vagas "em aberto" antes de a
       primeira gravar, e cada uma resolveu a rodada de novo: onde a primeira
       já tinha levado a 1ª preferência, a segunda descia pra 2ª, a terceira
       pra 3ª — e cada passada criava mais um jogador no elenco. O Berserkers
       saiu da pick #5 com três novatos.

       Agora a sessão é trancada (FOR UPDATE) antes de ler vaga nenhuma. Quem
       chega depois espera a primeira terminar, relê a sessão já concluída e
       vai embora. */
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT * FROM draft_sessions WHERE id = ? FOR UPDATE');
    $stmt->execute([$draftSessionId]);
    $session = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$session || $session['status'] !== 'in_progress' || (int)$session['current_round'] !== 2) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return;
    }

    $stmtSeasonNum = $pdo->prepare('SELECT season_number FROM seasons WHERE id = ?');
    $stmtSeasonNum->execute([$session['season_id']]);
    $draftSeasonNumber = (int)($stmtSeasonNum->fetchColumn() ?: 1);

    $stmtRoundSize = $pdo->prepare('SELECT COUNT(*) FROM draft_order WHERE draft_session_id = ? AND round = 2');
    $stmtRoundSize->execute([$draftSessionId]);
    $roundSize = (int)$stmtRoundSize->fetchColumn();

    $stmtPicks = $pdo->prepare('SELECT * FROM draft_order WHERE draft_session_id = ? AND round = 2 AND picked_player_id IS NULL ORDER BY pick_position ASC');
    $stmtPicks->execute([$draftSessionId]);
    $picks = $stmtPicks->fetchAll(PDO::FETCH_ASSOC);

    // As preferências de cada vaga, na ordem em que o GM as colocou.
    $stmtMocks = $pdo->prepare('SELECT draft_order_id, player_id, preferencia
                                  FROM draft_round2_mocks
                                 WHERE draft_order_id IN (SELECT id FROM draft_order
                                                           WHERE draft_session_id = ? AND round = 2
                                                             AND picked_player_id IS NULL)
                              ORDER BY draft_order_id, preferencia ASC');
    $stmtMocks->execute([$draftSessionId]);
    $mockByPick = [];
    foreach ($stmtMocks->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $mockByPick[(int)$m['draft_order_id']][] = (int)$m['player_id'];
    }

    /* A fila da rodada 1 não é consultada aqui: ela já virou preferência
       desta vaga quando a rodada 2 abriu (herdarFilaDaRodada1). Ler de novo
       faria a lista voltar pra quem tivesse apagado uma preferência herdada
       de propósito. */

    try {
        $claimed = [];
        foreach ($picks as $pick) {
            /*
             * DESCE A LISTA até achar quem ainda está livre.
             *
             * A pick 34 que pediu o LeBron não fica sem ninguém porque a 31 o
             * levou: vai pra segunda opção, e depois pra terceira. Antes era
             * uma escolha só, e perder o jogador significava a vaga evaporar.
             */
            $playerId = null;
            $player = null;
            foreach (($mockByPick[(int)$pick['id']] ?? []) as $candidato) {
                if (isset($claimed[$candidato])) continue;   // levado nesta mesma passada
                $stmtPlayer = $pdo->prepare('SELECT * FROM draft_pool WHERE id = ? AND draft_status = "available"');
                $stmtPlayer->execute([$candidato]);
                $achado = $stmtPlayer->fetch(PDO::FETCH_ASSOC);
                if ($achado) { $playerId = $candidato; $player = $achado; break; }
            }
            // Sem nenhuma das preferências livre, a vaga fica em aberto pro admin.
            if (!$playerId) continue;

            $targetTeamId = (int)$pick['team_id'];
            $pickNumber = (($pick['round'] - 1) * $roundSize) + $pick['pick_position'];

            // Segunda trava, a da vaga: só grava em vaga ainda vazia. Uma pick
            // feita à mão no mesmo instante não é sobrescrita, nem ganha um
            // segundo jogador no elenco.
            $stmtVaga = $pdo->prepare('UPDATE draft_order SET picked_player_id = ?, picked_at = NOW()
                                        WHERE id = ? AND picked_player_id IS NULL');
            $stmtVaga->execute([$playerId, (int)$pick['id']]);
            if ($stmtVaga->rowCount() === 0) continue;
            $pdo->prepare('UPDATE draft_pool SET draft_status = "drafted", drafted_by_team_id = ?, draft_order = ? WHERE id = ?')
                ->execute([$targetTeamId, $pickNumber, $playerId]);
            draftCancelarWaiverDaSobra($pdo, (int)$playerId);
            // A pick que acabou de virar jogador nao pode mais ser negociada:
            // a proposta pendente que a inclui morre aqui, e nao so quando
            // alguem abrir a tela de trocas.
            cancelarTrocasComPickUsada($pdo, null, true);

            $playerName = trim((string)($player['name'] ?? ''));
            $stmtExisting = $pdo->prepare('SELECT id FROM players WHERE team_id = ? AND name = ? LIMIT 1');
            $stmtExisting->execute([$targetTeamId, $playerName]);
            if (!$stmtExisting->fetchColumn()) {
                try {
                    $pdo->prepare('INSERT INTO players (team_id, drafted_by_team_id, drafted_season_number, draft_round, draft_pick_position, name, position, age, ovr, role, available_for_trade) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "Banco", 0)')
                        ->execute([$targetTeamId, $targetTeamId, $draftSeasonNumber, (int)$pick['round'], (int)$pick['pick_position'], $playerName, $player['position'], (int)$player['age'], (int)$player['ovr']]);
                } catch (Exception $e) {
                    if (!str_contains($e->getMessage(), 'unique_player_per_team')) throw $e;
                }
            }

            $claimed[$playerId] = true;
        }

        draftEncerrarSessao($pdo, (int)$draftSessionId);
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('resolveRound2MocksIfDue: ' . $e->getMessage());
    }
}

// ========== GET ==========
if ($method === 'GET') {
    $action = $_GET['action'] ?? 'active_draft';

    switch ($action) {
        /* O QUE ESTÁ NO AR AGORA. Consultado de poucos em poucos segundos
           por quem está assistindo, então devolve o mínimo: a ordem, o que
           já foi revelado e a hora da última mudança — é por ela que a tela
           decide se tem algo novo antes de redesenhar qualquer coisa.

           Aberto a qualquer um da plataforma: assistir à cerimônia é o
           ponto. Publicar e revelar é que são do admin. */
        case 'lottery_transmissao': {
            $sid = (int)($_GET['draft_session_id'] ?? 0);
            if (!$sid) { echo json_encode(['success' => true, 'no_ar' => false]); exit; }
            garantirTabelaTransmissao($pdo);
            // A tabela da ordem mudou depois da cerimônia? Então a cerimônia
            // é desfeita e quem assiste vê a loteria voltar a "a sortear".
            loteriaSeguirTabela($pdo, $sid);
            $st = $pdo->prepare('SELECT ordem, ajustes, reveladas, atualizado_em
                                   FROM lottery_broadcast WHERE draft_session_id = ?');
            $st->execute([$sid]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) { echo json_encode(['success' => true, 'no_ar' => false]); exit; }

            /* A TRANSMISSÃO SÓ CONTA O QUE JÁ FOI ANUNCIADO.
               A ordem sorteada mora aqui inteira — é ela que faz todo mundo
               ver a mesma cerimônia —, mas devolvê-la inteira entregava o
               resultado a quem chamasse a API no meio do sorteio. Cada vaga
               ainda na urna vai como lugar vazio: a tela desenha o
               "Aguardando" do mesmo jeito e o nome só chega na revelação.

               Duas exceções, as duas necessárias:
               — a cauda de playoff, que não é sorteada (sai da campanha) e já
                 era pública antes de a loteria começar;
               — QUEM CONDUZ a cerimônia, que precisa da ordem inteira pra
                 revelar a próxima. Ele é quem sorteou; esconder dele só
                 quebraria a tela dele depois de um F5. */
            $reveladas = array_values(array_filter(array_map('intval', explode(',', (string)$row['reveladas']))));
            $ordemCompleta = json_decode($row['ordem'], true) ?: [];

            if (draftConduzALiga($pdo, $sid, $user)) {
                $ordemPublica = $ordemCompleta;
            } else {
                $jaSaiu = array_flip($reveladas);
                $ordemPublica = [];
                foreach ($ordemCompleta as $o) {
                    $pos = (int)($o['position'] ?? 0);
                    $ehPlayoff = ($o['source'] ?? '') === 'playoff';
                    $ordemPublica[] = ($ehPlayoff || isset($jaSaiu[$pos]))
                        ? $o
                        : ['position' => $pos, 'source' => $o['source'] ?? 'lottery'];
                }
            }

            echo json_encode([
                'success'   => true,
                'no_ar'     => true,
                'ordem'     => $ordemPublica,
                'ajustes'   => json_decode((string)$row['ajustes'], true) ?: [],
                'reveladas' => $reveladas,
                'em'        => $row['atualizado_em'],
            ]);
            break;
        }

        /* CONFERIR AS PICKS DA ORDEM — só leitura.
           Responde "as picks que comprei estão comigo?" sem que perguntar
           mude nada: compara, vaga por vaga, quem está escolhendo com quem
           deveria pela tabela de picks, já com o swap resolvido. */
        case 'conferir_picks': {
            $sid = (int)($_GET['draft_session_id'] ?? 0);
            if (!$sid) { echo json_encode(['success' => false, 'error' => 'draft_session_id obrigatório']); exit; }

            /* A conferência fala de vagas por número ("a 6 está com quem
               não devia"), então no meio da cerimônia ela contaria a ordem.
               Enquanto tem escolha na urna, só quem conduz consulta. */
            if (draftPosicoesNaUrna($pdo, $sid) && !draftConduzALiga($pdo, $sid, $user)) {
                echo json_encode(['success' => false,
                    'error' => 'A loteria está sendo revelada agora — a conferência volta quando a ordem terminar de sair.']);
                exit;
            }

            $conf = draftConferirOrdem($pdo, $sid);

            // Ids viram nomes: quem lê é uma pessoa.
            $ids = [];
            foreach ($conf['divergencias'] as $d) { $ids[] = $d['origem']; $ids[] = $d['esta_com']; $ids[] = $d['deveria']; }
            foreach ($conf['swaps'] as $s) { $ids[] = $s['melhor_dono']; $ids[] = $s['melhor_de']; $ids[] = $s['pior_dono']; $ids[] = $s['pior_de']; }
            foreach ($conf['sem_pick'] as $s) $ids[] = $s['origem'];
            foreach ($conf['origem_repetida'] as $o) $ids[] = $o['time'];
            foreach ($conf['pick_duplicada'] as $q) {
                $ids[] = $q['origem'];
                foreach ($q['linhas'] as $l) $ids[] = $l['dono'];
            }
            foreach ($conf['protecoes'] as $p) { $ids[] = $p['origem']; $ids[] = $p['dono']; }
            $nomes = draftNomesDosTimes($pdo, $ids);
            $nome = fn($id) => $nomes[(int)$id] ?? ('Time ' . (int)$id);

            $conf['divergencias'] = array_map(fn($d) => $d + [
                'origem_nome'   => $nome($d['origem']),
                'esta_com_nome' => $nome($d['esta_com']),
                'deveria_nome'  => $nome($d['deveria']),
            ], $conf['divergencias']);
            $conf['swaps'] = array_map(fn($s) => $s + [
                'melhor_dono_nome' => $nome($s['melhor_dono']),
                'melhor_de_nome'   => $nome($s['melhor_de']),
                'pior_dono_nome'   => $nome($s['pior_dono']),
                'pior_de_nome'     => $nome($s['pior_de']),
            ], $conf['swaps']);
            $conf['sem_pick']        = array_map(fn($s) => $s + ['origem_nome' => $nome($s['origem'])], $conf['sem_pick']);
            $conf['origem_repetida'] = array_map(fn($o) => $o + ['time_nome' => $nome($o['time'])], $conf['origem_repetida']);
            $conf['pick_duplicada'] = array_map(fn($q) => $q + [
                'origem_nome' => $nome($q['origem']),
                'linhas'      => array_map(fn($l) => $l + ['dono_nome' => $nome($l['dono'])], $q['linhas']),
            ], $conf['pick_duplicada']);
            $conf['protecoes'] = array_map(fn($p) => $p + [
                'origem_nome' => $nome($p['origem']),
                'dono_nome'   => $nome($p['dono']),
            ], $conf['protecoes']);

            echo json_encode(['success' => true] + $conf);
            break;
        }

        // Buscar draft ativo da liga
        case 'active_draft':
            $league = $_GET['league'] ?? ($team['league'] ?? null);
            if (!$league) {
                echo json_encode(['success' => false, 'error' => 'Liga não especificada']);
                exit;
            }

            $stmt = $pdo->prepare(
                "SELECT ds.*, s.season_number, s.year
                 FROM draft_sessions ds
                 INNER JOIN seasons s ON ds.season_id = s.id
                 WHERE ds.league = ? AND ds.status IN ('setup', 'in_progress')
                   AND s.sprint_id = ?
                 ORDER BY s.season_number DESC, ds.created_at DESC LIMIT 1"
            );
            $stmt->execute([$league, loteriaSprintAtiva($pdo, $league) ?? 0]);
            $draft = $stmt->fetch(PDO::FETCH_ASSOC);
            /* A CLASSE QUE ESTE DRAFT DISTRIBUI, que não é o ano da temporada
               dele: o draft da temporada de 2019 entrega a classe de 2020 (é
               assim no basquete e é assim que as picks foram criadas). A tela
               mostrava só 2019 e o GM via as picks de 2020 saindo da mesa —
               veio parar no grupo como "o draft está com bug". Quem calcula é
               draftAnoDasPicks, o mesmo que as picks e a loteria usam. */
            if ($draft) {
                $draft['ano_das_picks'] = draftAnoDasPicks($pdo, (int)$draft['season_id']);
            }
            /* O DRAFT TEM UM RELÓGIO SÓ: o do bot — 3 minutos por pick na 1ª
               rodada (round1_pick_deadline_ts, logo abaixo) e os 20 minutos de
               mock na 2ª. Aqui saía também um pick_deadline_ts de 30 minutos
               que só alimentava um cronômetro no painel do admin: um segundo
               número, contando outra coisa, na mesma pick. Removido em
               25/09/2026 a pedido do Marcos. O painel trata a ausência do
               campo sozinho — o timer simplesmente não aparece. */
            /* Relógio da 1ª rodada: o prazo da pick atual, quando o relógio já
               está armado. Fórmula igual à do autopick — maior entre o início
               da pick e a hora marcada.

               O PRAZO VEM DA CONSTANTE, e isso não é detalhe: aqui estava 300
               cravado (5 min) enquanto o autopick usa
               DRAFT_AUTOPICK_PRAZO_CURTO, que é 180. A tela contava cinco
               minutos e o jogador era escolhido aos três — o GM via "faltam 2
               minutos" com a pick já resolvida. Os dois números agora saem do
               mesmo lugar, e o front recebe o prazo junto pra não recalcular
               com um valor próprio. */
            require_once dirname(__DIR__) . '/backend/draft_autopick.php';
            if ($draft) {
                $draft['round1_pick_prazo_seg'] = DRAFT_AUTOPICK_PRAZO_CURTO;
            }
            if ($draft && !empty($draft['round1_clock_start_at'])) {
                $clockStartTs = strtotime($draft['round1_clock_start_at']);
                if (time() >= $clockStartTs && !empty($draft['current_pick_started_at'])) {
                    $effectiveStart = max(strtotime($draft['current_pick_started_at']), $clockStartTs);
                    $draft['round1_pick_deadline_ts'] = $effectiveStart + DRAFT_AUTOPICK_PRAZO_CURTO;
                }
            }

            echo json_encode(['success' => true, 'draft' => $draft]);
            break;

        /**
         * O MOCK DA TEMPORADA, enquanto o draft ainda está sendo configurado.
         *
         * Entre definir a classe e rodar a loteria existe uma espera em que a
         * página de drafts não tinha nada pra mostrar — e é justamente a
         * semana em que a liga mais quer olhar pro draft. Aqui saem as duas
         * metades do que ela quer ver:
         *
         *  - os CALOUROS na ordem da classe (ordem, nome e posição). Sem OVR e
         *    sem idade de propósito: todo mundo entra no pool com 60/18, então
         *    mostrar esses números seria mostrar uma informação falsa — o que
         *    o jogador é de verdade só se sabe no 2K.
         *
         *  - a ORDEM PROJETADA, no modelo do 2K: o pior time do power ranking
         *    pega a primeira. É projeção, não sorteio: a loteria de verdade
         *    sai da campanha e ainda não rodou.
         *
         * E ao lado de cada pick, quem é o DONO dela hoje — pick trocada
         * aparece com o time de origem e com quem ficou, que é a informação
         * que some quando se olha só o power ranking.
         */
        case 'draft_preview':
            $league = $_GET['league'] ?? ($team['league'] ?? null);
            if (!$league) {
                echo json_encode(['success' => false, 'error' => 'Liga não especificada']);
                exit;
            }

            $stmt = $pdo->prepare(
                "SELECT ds.id, ds.season_id, ds.status, ds.total_rounds, s.season_number, s.year
                 FROM draft_sessions ds
                 INNER JOIN seasons s ON ds.season_id = s.id
                 WHERE ds.league = ? AND ds.status IN ('setup', 'in_progress')
                   AND s.sprint_id = ?
                 ORDER BY s.season_number DESC, ds.created_at DESC LIMIT 1"
            );
            $stmt->execute([$league, loteriaSprintAtiva($pdo, $league) ?? 0]);
            $sessao = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$sessao) {
                echo json_encode(['success' => true, 'pool' => [], 'projecao' => [], 'session' => null]);
                exit;
            }

            // Os calouros na ordem da classe. pick_hint é a ordem que veio do
            // cadastro; quem não tem vai pro fim, por nome, pra lista nunca
            // sair embaralhada de um carregamento pro outro.
            $stmt = $pdo->prepare(
                /* OVR, idade e notas entram aqui desde que a classe passou a
                   vir do CSV do jogo: antes todo calouro era 60/18 e mostrar
                   isso era inventar informação. Agora o número é real, e é o
                   que o GM usa pra comparar um prospecto com outro. */
                "SELECT id, name, position, pick_hint, ovr, age, notas
                 FROM draft_pool WHERE season_id = ?
                 ORDER BY COALESCE(pick_hint, 999999) ASC, name ASC"
            );
            $stmt->execute([(int)$sessao['season_id']]);
            $pool = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $i => $p) {
                $pool[] = [
                    'ordem'    => $i + 1,
                    'name'     => $p['name'],
                    'position' => $p['position'],
                    /* Estes três estavam sendo buscados e jogados fora aqui:
                       a consulta acima já pedia ovr/age/notas, mas a linha
                       montada só levava nome e posição — por isso o mock
                       continuava sem OVR e sem letrinha por mais que a classe
                       tivesse. A tela só mostra quando há `notas`. */
                    'ovr'      => $p['ovr'],
                    'age'      => $p['age'],
                    'notas'    => $p['notas'],
                ];
            }

            /* A ORDEM DE VERDADE, QUANDO ELA JÁ EXISTE.
               Depois que a loteria é revelada e confirmada, a ordem vira
               linha em `draft_order` — e a partir daí a projeção pelo power
               ranking está errada: ela mostra quem seria, não quem é. O mock
               passa a seguir a ordem sorteada, que é a que vai acontecer.

               Sem loteria confirmada, continua a projeção de sempre: power
               ranking de trás pra frente, o mais fraco na frente.

               A ordem é guardada POR RODADA, e é assim que ela é lida: a 2ª
               rodada pode não repetir a 1ª (swap, pick movida), e o laço lá
               embaixo pede a lista da rodada que está montando. */
            $ordemReal = [];
            try {
                /* original_team_id, NÃO team_id: a linha guarda os dois — de
                   quem é o SLOT (o que a loteria sorteou) e quem é o dono da
                   pick hoje. Daqui pra baixo o dono sai do mapa $dono, montado
                   da tabela `picks`, que é a fonte viva de trade e swap; se a
                   ordem já viesse com o dono, o mapa remapearia por cima e o
                   "via" apontaria pro time errado. */
                $stOr = $pdo->prepare('SELECT round,
                                              COALESCE(NULLIF(original_team_id,0), team_id) AS slot_team_id
                                         FROM draft_order
                                        WHERE draft_session_id = ?
                                     ORDER BY round ASC, pick_position ASC');
                $stOr->execute([(int)$sessao['id']]);
                foreach ($stOr->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    if (!(int)$r['slot_team_id']) continue;
                    $ordemReal[(int)$r['round']][] = (int)$r['slot_team_id'];
                }
            } catch (Throwable $e) {
                error_log('[draft/mock] ordem real: ' . $e->getMessage());
            }

            require_once __DIR__ . '/../backend/power_ranking.php';
            $forca = fbaPowerRanking($pdo, $league);
            $projecao = [];
            if ($forca) {
                /* `draft_order` guarda só o id do time, e daqui pra baixo o
                   laço lê $t['team_name'], $t['team_photo'] e companhia. Então
                   a ordem sorteada é traduzida nas MESMAS linhas do power
                   ranking, na ordem dela — id que não estiver no ranking (time
                   removido da liga, por exemplo) fica de fora em vez de virar
                   uma linha pela metade. Sem loteria confirmada, segue a
                   projeção de sempre: ranking de trás pra frente. */
                $porId = [];
                foreach ($forca as $t) $porId[(int)$t['team_id']] = $t;

                $projetado = array_reverse($forca);
                $ordemDaRodada = function (int $rodada) use ($ordemReal, $porId, $projetado): array {
                    $ids = $ordemReal[$rodada] ?? [];
                    if (!$ids) return $projetado;
                    $linhas = [];
                    foreach ($ids as $tid) {
                        if (isset($porId[$tid])) $linhas[] = $porId[$tid];
                    }
                    return $linhas ?: $projetado;
                };

                // Dono atual de cada pick desta temporada, por rodada. A chave
                // é o time de ORIGEM: é a pick "do" time, mesmo estando com
                // outro.
                $dono = ['1' => [], '2' => []];
                try {
                    /*
                     * A PICK É ACHADA PELO ANO, NUNCA PELO season_id.
                     *
                     * season_id diz onde a pick foi GERADA, não qual draft a
                     * distribui: as cinco temporadas futuras de cada time
                     * nascem juntas, com o mesmo season_id. Filtrando só por
                     * ele vinham as 5 linhas de cada time e o foreach ficava
                     * com a última — o Texas tinha a própria pick de 1ª e o
                     * mock mostrava "Honolulu via Texas", que é a pick dele de
                     * quatro anos à frente.
                     *
                     * draftAnoDasPicks é a mesma função que a troca de picks e
                     * a loteria usam; ela resolve o ano da temporada e cai no
                     * ano seguinte disponível quando não há picks do ano exato.
                     */
                    $anoDasPicks = draftAnoDasPicks($pdo, (int)$sessao['season_id']);

                    // Swap e proteção vêm junto: uma pick trocada não diz a
                    // mesma coisa que uma pick trocada COM swap, e quem olha o
                    // mock precisa ver a condição antes de contar com ela.
                    // Os selos saem de protecaoSelosLista, que é a mesma fonte
                    // das trades e do WhatsApp — repetir a regra aqui era como
                    // a proteção já sumiu de uma tela antes.
                    $sp = $pdo->prepare(
                        "SELECT p.round, p.original_team_id, p.team_id,
                                p.swap_type, p.protection, p.protection_resultado,
                                CONCAT(COALESCE(t.city,''), ' ', COALESCE(t.name,'')) AS dono_nome,
                                t.photo_url AS dono_logo,
                                CONCAT(COALESCE(sp2.city,''), ' ', COALESCE(sp2.name,'')) AS swap_com
                         FROM picks p
                         JOIN teams orig ON orig.id = p.original_team_id
                         LEFT JOIN teams t ON t.id = p.team_id
                         LEFT JOIN picks pp ON pp.id = p.swap_pair_pick_id
                         LEFT JOIN teams sp2 ON sp2.id = pp.original_team_id
                         WHERE CAST(p.season_year AS UNSIGNED) = ?
                           AND orig.league = ?
                           AND p.round IN ('1','2')"
                    );
                    $sp->execute([$anoDasPicks, $league]);
                    foreach ($sp->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $dono[(string)$r['round']][(int)$r['original_team_id']] = [
                            'team_id'  => (int)$r['team_id'],
                            'nome'     => trim((string)$r['dono_nome']),
                            'logo'     => $r['dono_logo'] ?? null,
                            'swap_com' => trim((string)($r['swap_com'] ?? '')),
                            'selos'    => protecaoSelosLista($r),
                        ];
                    }
                } catch (Throwable $e) {
                    // Temporada sem picks cadastradas: a projeção sai só com o
                    // time de origem, que ainda é a metade útil.
                }

                // As duas rodadas, na mesma ordem — a classe costuma ter mais
                // calouros do que times, e com só a 1ª metade da lista ficava
                // sem time nenhum ao lado.
                $totalRodadas = max(1, min(2, (int)($sessao['total_rounds'] ?? 2)));
                for ($rodada = 1; $rodada <= $totalRodadas; $rodada++) {
                    foreach ($ordemDaRodada($rodada) as $i => $t) {
                        $d = $dono[(string)$rodada][$t['team_id']] ?? null;
                        $projecao[] = [
                            'pick'          => count($projecao) + 1,
                            'rodada'        => $rodada,
                            'pick_na_rodada'=> $i + 1,
                            'team_id'       => $t['team_id'],
                            'team_name'     => $t['team_name'],
                            'team_photo'    => $t['team_photo'],
                            'owner_name'    => $t['owner_name'],
                            'power_posicao' => $t['posicao'],
                            'dono_team_id'  => $d['team_id'] ?? $t['team_id'],
                            'dono_nome'     => ($d['nome'] ?? '') !== '' ? $d['nome'] : $t['team_name'],
                            // O escudo é o do DONO: é o time que vai escolher.
                            'dono_logo'     => ($d && $d['team_id'] !== $t['team_id'])
                                               ? ($d['logo'] ?? null) : $t['team_photo'],
                            'swap_com'      => $d['swap_com'] ?? '',
                            'selos'         => $d['selos'] ?? [],
                            'trocada'       => $d && $d['team_id'] !== $t['team_id'],
                        ];
                    }
                }
            }

            echo json_encode(['success' => true, 'session' => $sessao,
                              'pool' => $pool, 'projecao' => $projecao,
                              // A tela troca o aviso: projeção x ordem sorteada.
                              // Vale a 1ª rodada — é a que a loteria define.
                              'ordem_real' => !empty($ordemReal[1])]);
            break;

        // Buscar ordem de draft e status das picks
        case 'draft_order':
            $draftSessionId = $_GET['draft_session_id'] ?? null;
            if (!$draftSessionId) {
                echo json_encode(['success' => false, 'error' => 'draft_session_id obrigatório']);
                exit;
            }

            /* A ORDEM SE ACERTA SOZINHA AO SER LIDA.
               draft_order.team_id é um CACHE de quem é dono da pick, e cache
               desatualizado aqui é a tela do draft mostrando um time e a
               Trade Machine mostrando outro pra mesma escolha. Era o que
               acontecia: a pick do Houston comprada pelo San Antonio
               aparecia certa na troca e, no quadro, a vaga do Houston ainda
               com o Houston.
               Sincronizar só nos três momentos de escrita (aplicar a ordem,
               abrir o draft, aceitar troca) deixava buracos — bastava uma
               troca aceita antes de a correção existir. Aqui a leitura passa
               a ser a garantia, e não sobra passo pra alguém esquecer.
               É barato: a função calcula em memória e só grava a diferença,
               então no caso normal são leituras e nenhuma escrita. */
            try {
                $stStatus = $pdo->prepare('SELECT status FROM draft_sessions WHERE id = ?');
                $stStatus->execute([(int)$draftSessionId]);
                if (in_array((string)$stStatus->fetchColumn(), ['setup', 'in_progress'], true)) {
                    draftSincronizarOrdem($pdo, (int)$draftSessionId);
                }
            } catch (Throwable $e) {
                // Ordem desatualizada é melhor que tela em branco.
                error_log('[draft_order/sync] ' . $e->getMessage());
            }

            $stmt = $pdo->prepare(
                "SELECT do.*, 
                        t.city as team_city, t.name as team_name, t.photo_url as team_photo,
                        ot.city as original_city, ot.name as original_name,
                        tf.city as traded_from_city, tf.name as traded_from_name,
                        dp.name as player_name, dp.position as player_position, dp.ovr as player_ovr,
                        /* As letrinhas e a idade da classe, quando ela veio do CSV do jogo.
                           Nulas na classe cadastrada na mao. @see backend/draft_class_csv.php */
                        dp.age as player_age, dp.notas as player_notas
                 FROM draft_order do
                 INNER JOIN teams t ON do.team_id = t.id
                 INNER JOIN teams ot ON do.original_team_id = ot.id
                 LEFT JOIN teams tf ON do.traded_from_team_id = tf.id
                 LEFT JOIN draft_pool dp ON do.picked_player_id = dp.id
                 WHERE do.draft_session_id = ?
                 ORDER BY do.round ASC, do.pick_position ASC"
            );
            $stmt->execute([$draftSessionId]);
            $order = $stmt->fetchAll(PDO::FETCH_ASSOC);

            /* O QUE AINDA ESTÁ NA URNA NÃO SAI DAQUI.
               A escolha revelada vira vaga no banco na hora, e é isso que faz
               ela valer. Mas se por qualquer caminho a ordem inteira tiver
               sido gravada antes do fim da cerimônia, esta resposta contaria o
               resultado pra quem abrisse a tela do draft — ou chamasse a API.
               A liga descobre a ordem na revelação, e em lugar nenhum antes. */
            $naUrna = draftPosicoesNaUrna($pdo, (int)$draftSessionId);
            if ($naUrna) {
                // Vale pras duas rodadas: a 2ª repete a ordem da 1ª, então
                // deixar a vaga 6 da 2ª rodada visível contaria quem tem a 6.
                $order = array_values(array_filter($order, fn($o) =>
                    !isset($naUrna[(int)$o['pick_position']])));
            }

            $stmtSession = $pdo->prepare(
                "SELECT ds.*, s.season_number, s.year
                 FROM draft_sessions ds
                 INNER JOIN seasons s ON ds.season_id = s.id
                 WHERE ds.id = ?"
            );
            $stmtSession->execute([$draftSessionId]);
            $session = $stmtSession->fetch(PDO::FETCH_ASSOC);

            echo json_encode([
                'success' => true,
                'session' => $session,
                'order' => $order
            ]);
            break;

        case 'league_teams':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Sem permissão']);
                exit;
            }

            $league = $_GET['league'] ?? ($team['league'] ?? null);
            if (!$league) {
                echo json_encode(['success' => false, 'error' => 'Liga não especificada']);
                exit;
            }

            $stmt = $pdo->prepare('SELECT id, city, name FROM teams WHERE league = ? ORDER BY name ASC, city ASC');
            $stmt->execute([$league]);
            $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(['success' => true, 'teams' => $teams]);
            break;

        // Buscar jogadores disponíveis para draft
        case 'available_players':
            $seasonId = $_GET['season_id'] ?? null;
            if (!$seasonId) {
                echo json_encode(['success' => false, 'error' => 'season_id obrigatório']);
                exit;
            }

            $stmt = $pdo->prepare(
                "SELECT * FROM draft_pool
                 WHERE season_id = ? AND draft_status = 'available'
                 ORDER BY COALESCE(pick_hint, 999999) ASC, ovr DESC, name ASC"
            );
            $stmt->execute([$seasonId]);
            $players = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(['success' => true, 'players' => $players]);
            break;

        // "Ver Jogadores" (board completo): TODOS os jogadores da temporada,
        // disponíveis ou já draftados, na mesma ordem fixa — ao contrário de
        // available_players, não filtra por status, pra quem já saiu continuar
        // aparecendo (cinza, no front) na posição/ordem dele.
        case 'board_players':
            $seasonId = $_GET['season_id'] ?? null;
            if (!$seasonId) {
                echo json_encode(['success' => false, 'error' => 'season_id obrigatório']);
                exit;
            }

            $stmt = $pdo->prepare(
                "SELECT * FROM draft_pool
                 WHERE season_id = ?
                 ORDER BY COALESCE(pick_hint, 999999) ASC, ovr DESC, name ASC"
            );
            $stmt->execute([$seasonId]);
            $players = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(['success' => true, 'players' => $players]);
            break;

        // Verificar se é a vez do time
        case 'my_turn':
            $draftSessionId = $_GET['draft_session_id'] ?? null;
            if (!$draftSessionId || !$team) {
                echo json_encode(['success' => false, 'error' => 'Parâmetros inválidos']);
                exit;
            }

            $stmtSession = $pdo->prepare('SELECT * FROM draft_sessions WHERE id = ? AND status = "in_progress"');
            $stmtSession->execute([$draftSessionId]);
            $session = $stmtSession->fetch(PDO::FETCH_ASSOC);

            if (!$session) {
                echo json_encode(['success' => true, 'is_my_turn' => false, 'reason' => 'Draft não está em andamento']);
                exit;
            }

            $stmtPick = $pdo->prepare(
                "SELECT do.*, t.city, t.name
                 FROM draft_order do
                 INNER JOIN teams t ON do.team_id = t.id
                 WHERE do.draft_session_id = ?
                   AND do.round = ?
                   AND do.pick_position = ?
                   AND do.picked_player_id IS NULL"
            );
            $stmtPick->execute([$draftSessionId, $session['current_round'], $session['current_pick']]);
            $currentPick = $stmtPick->fetch(PDO::FETCH_ASSOC);

            $isMyTurn = $currentPick && (int)$currentPick['team_id'] === (int)$team['id'];

            echo json_encode([
                'success' => true,
                'is_my_turn' => $isMyTurn,
                'current_pick' => $currentPick,
                'session' => $session
            ]);
            break;

        // Buscar histórico de draft de uma temporada
        case 'draft_history':
            $seasonId = $_GET['season_id'] ?? null;
            $league = $_GET['league'] ?? ($team['league'] ?? null);
            if (!$seasonId && !$league) {
                echo json_encode(['success' => false, 'error' => 'season_id ou league obrigatório']);
                exit;
            }

            if ($seasonId) {
                $stmt = $pdo->prepare(
                    "SELECT s.*, ds.status as draft_status, ds.id as draft_session_id
                     FROM seasons s
                     LEFT JOIN draft_sessions ds ON ds.season_id = s.id
                     WHERE s.id = ?"
                );
                $stmt->execute([$seasonId]);
                $season = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$season) {
                    echo json_encode(['success' => false, 'error' => 'Temporada não encontrada']);
                    exit;
                }
                // A classe deste draft — ver a nota em 'active_draft'.
                $season['ano_das_picks'] = draftAnoDasPicks($pdo, (int)$season['id']);

                if (!empty($season['draft_order_snapshot'])) {
                    $snapshot = json_decode($season['draft_order_snapshot'], true);
                    echo json_encode([
                        'success' => true,
                        'season' => $season,
                        'draft_order' => $snapshot,
                        'from_snapshot' => true
                    ]);
                    exit;
                }

                $stmtSession = $pdo->prepare('SELECT id FROM draft_sessions WHERE season_id = ?');
                $stmtSession->execute([$seasonId]);
                $sessionData = $stmtSession->fetch();

                if ($sessionData) {
                    $stmtOrder = $pdo->prepare(
                        "SELECT do.*, 
                                t.city as team_city, t.name as team_name, t.photo_url as team_photo,
                                ot.city as original_city, ot.name as original_name,
                                tf.city as traded_from_city, tf.name as traded_from_name,
                                dp.name as player_name, dp.position as player_position, dp.ovr as player_ovr,
                        /* As letrinhas e a idade da classe, quando ela veio do CSV do jogo.
                           Nulas na classe cadastrada na mao. @see backend/draft_class_csv.php */
                        dp.age as player_age, dp.notas as player_notas
                         FROM draft_order do
                         INNER JOIN teams t ON do.team_id = t.id
                         INNER JOIN teams ot ON do.original_team_id = ot.id
                         LEFT JOIN teams tf ON do.traded_from_team_id = tf.id
                         LEFT JOIN draft_pool dp ON do.picked_player_id = dp.id
                         WHERE do.draft_session_id = ?
                         ORDER BY do.round ASC, do.pick_position ASC"
                    );
                    $stmtOrder->execute([$sessionData['id']]);
                    $order = $stmtOrder->fetchAll(PDO::FETCH_ASSOC);

                    // Mesmo corte do 'draft_order': o histórico de uma sessão
                    // em cerimônia não pode contar o que ainda está na urna.
                    $naUrnaHist = draftPosicoesNaUrna($pdo, (int)$sessionData['id']);
                    if ($naUrnaHist) {
                        $order = array_values(array_filter($order, fn($o) =>
                            !isset($naUrnaHist[(int)$o['pick_position']])));
                    }

                    echo json_encode([
                        'success' => true,
                        'season' => $season,
                        'draft_order' => $order,
                        'draft_session_id' => $sessionData['id'],
                        'from_snapshot' => false
                    ]);
                    exit;
                }

                echo json_encode(['success' => true, 'season' => $season, 'draft_order' => [], 'from_snapshot' => false]);
                exit;
            }

            $stmt = $pdo->prepare(
                "SELECT s.id, s.season_number, s.year, s.league, s.status,
                        CASE WHEN s.draft_order_snapshot IS NOT NULL THEN 1 ELSE 0 END as has_snapshot,
                        ds.status as draft_status, ds.id as draft_session_id
                 FROM seasons s
                 LEFT JOIN draft_sessions ds ON ds.season_id = s.id
                 WHERE s.league = ?
                   AND s.sprint_id = (SELECT id FROM sprints WHERE league = ? AND status = 'active' ORDER BY id DESC LIMIT 1)
                 ORDER BY s.id DESC"
            );
            $stmt->execute([$league, $league]);
            $seasons = $stmt->fetchAll(PDO::FETCH_ASSOC);
            // A classe de cada draft — ver a nota em 'active_draft'.
            foreach ($seasons as &$_s) {
                $_s['ano_das_picks'] = draftAnoDasPicks($pdo, (int)$_s['id']);
            }
            unset($_s);

            echo json_encode(['success' => true, 'seasons' => $seasons]);
            break;

        // Jogadores disponíveis para preencher draft passado
        case 'available_players_for_past_draft':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $draftSessionId = $_GET['draft_session_id'] ?? null;
            if (!$draftSessionId) {
                echo json_encode(['success' => false, 'error' => 'draft_session_id obrigatório']);
                exit;
            }

            $stmtSession = $pdo->prepare('SELECT season_id FROM draft_sessions WHERE id = ?');
            $stmtSession->execute([$draftSessionId]);
            $session = $stmtSession->fetch();

            if (!$session) {
                echo json_encode(['success' => false, 'error' => 'Sessão de draft não encontrada']);
                exit;
            }

            $stmt = $pdo->prepare(
                "SELECT * FROM draft_pool 
                 WHERE season_id = ? AND draft_status = 'available'
                 ORDER BY ovr DESC, name ASC"
            );
            $stmt->execute([$session['season_id']]);
            $players = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(['success' => true, 'players' => $players]);
            break;

        // Board da 2ª rodada: todas as picks (round=2) da sessão, ordenadas por pick_position.
        // Cada time só vê o jogador do PRÓPRIO mock (has_mock indica se tem, sem revelar quem,
        // pras picks dos outros times); admin vê o mock de todo mundo. Resolve sozinho (lazy,
        // sem cron) se o prazo de 20min já passou.
        case 'round2_board':
            $draftSessionId = $_GET['draft_session_id'] ?? null;
            if (!$draftSessionId) {
                echo json_encode(['success' => false, 'error' => 'draft_session_id obrigatório']);
                exit;
            }
            ensureRound2DeadlineSet($pdo, (int)$draftSessionId);
            resolveRound2MocksIfDue($pdo, (int)$draftSessionId);

            $stmtDeadline = $pdo->prepare('SELECT round2_mock_deadline FROM draft_sessions WHERE id = ?');
            $stmtDeadline->execute([(int)$draftSessionId]);
            $deadline = $stmtDeadline->fetchColumn();

            $stmt = $pdo->prepare(
                /* Os DOIS times: `t` é quem escolhe (o dono atual da pick) e
                   `ot` é de quem era a vaga. A tela precisa dos dois — a
                   escolha do Coyotes que está com o Wyverns é escolhida pelo
                   Wyverns, mas continua sendo a vaga do Coyotes, e sem dizer
                   isso a lista parece fora de ordem. */
                "SELECT o.id AS draft_order_id, o.team_id, o.original_team_id,
                        o.pick_position, o.picked_player_id,
                        t.city AS team_city, t.name AS team_name,
                        ot.city AS origem_city, ot.name AS origem_name,
                        m.player_id AS mock_player_id, dp.name AS mock_player_name,
                        dp.position AS mock_player_position, dp.ovr AS mock_player_ovr
                 FROM draft_order o
                 INNER JOIN teams t ON o.team_id = t.id
                 LEFT JOIN teams ot ON ot.id = o.original_team_id
                 /* So a 1a preferencia no JOIN: com as tres, cada vaga viraria
                    tres linhas e a lista de picks triplicaria. As outras vem
                    numa consulta a parte, logo abaixo. */
                 LEFT JOIN draft_round2_mocks m ON m.draft_order_id = o.id AND m.preferencia = 1
                 LEFT JOIN draft_pool dp ON dp.id = m.player_id
                 WHERE o.draft_session_id = ? AND o.round = 2
                 ORDER BY o.pick_position ASC"
            );
            $stmt->execute([(int)$draftSessionId]);
            // Quantas vagas tem a 1ª rodada: é o quanto somar pra converter a
            // posição da 2ª (que recomeça do 1) na numeração corrida, que é
            // como a liga fala — "escolha 43", não "11ª da segunda".
            $stmtVagas = $pdo->prepare('SELECT COUNT(*) FROM draft_order WHERE draft_session_id = ? AND round = 1');
            $stmtVagas->execute([(int)$draftSessionId]);
            $vagasR1 = (int)$stmtVagas->fetchColumn();

            /* As três preferências de cada vaga, numa consulta só. Só quem é
               dono da pick (ou o admin) enxerga — a lista de preferência é
               justamente o que ninguém pode ver antes do fechamento. */
            $prefsPorPick = [];
            $stPref = $pdo->prepare('SELECT m.draft_order_id, m.preferencia, m.player_id,
                                            dp.name, dp.position, dp.ovr
                                       FROM draft_round2_mocks m
                                       JOIN draft_pool dp ON dp.id = m.player_id
                                      WHERE m.draft_order_id IN (SELECT id FROM draft_order
                                                                  WHERE draft_session_id = ? AND round = 2)
                                   ORDER BY m.draft_order_id, m.preferencia ASC');
            $stPref->execute([(int)$draftSessionId]);
            foreach ($stPref->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $prefsPorPick[(int)$p['draft_order_id']][] = [
                    'preferencia' => (int)$p['preferencia'],
                    'player_id'   => (int)$p['player_id'],
                    'name'        => $p['name'],
                    'position'    => $p['position'],
                    'ovr'         => (int)$p['ovr'],
                ];
            }

            $myTeamId = $team['id'] ?? null;
            $picks = array_map(function ($r) use ($isAdmin, $myTeamId, $vagasR1, $prefsPorPick) {
                $isOwn = $myTeamId && (int)$r['team_id'] === (int)$myTeamId;
                $canSeeMock = $isAdmin || $isOwn;
                return [
                    'draft_order_id' => (int)$r['draft_order_id'],
                    'team_id' => (int)$r['team_id'],
                    'team_name' => trim($r['team_city'] . ' ' . $r['team_name']),
                    // Só quando a vaga não é de quem escolhe: numa pick que
                    // nunca foi trocada, repetir o nome não informa nada.
                    'via' => ((int)$r['original_team_id'] !== (int)$r['team_id'])
                        ? trim(($r['origem_city'] ?? '') . ' ' . ($r['origem_name'] ?? '')) : null,
                    'pick_position' => (int)$r['pick_position'],
                    'pick_overall' => $vagasR1 + (int)$r['pick_position'],
                    'picked_player_id' => $r['picked_player_id'] !== null ? (int)$r['picked_player_id'] : null,
                    'is_own' => (bool)$isOwn,
                    'has_mock' => $r['mock_player_id'] !== null,
                    'mock_player' => ($canSeeMock && $r['mock_player_id'] !== null) ? [
                        'id' => (int)$r['mock_player_id'],
                        'name' => $r['mock_player_name'],
                        'position' => $r['mock_player_position'],
                        'ovr' => (int)$r['mock_player_ovr'],
                    ] : null,
                    // A lista de preferência inteira, só pro dono e pro admin.
                    'preferencias' => $canSeeMock ? ($prefsPorPick[(int)$r['draft_order_id']] ?? []) : [],
                    /* QUANTAS, esse todo mundo vê. Saber que a vaga já tem
                       escolha não entrega nada — o segredo é QUEM foi
                       escolhido. E sem isso a grade dizia "Sem escolha" nas
                       vagas dos outros mesmo com as três preenchidas. */
                    'prefs_count' => count($prefsPorPick[(int)$r['draft_order_id']] ?? []),
                ];
            }, $stmt->fetchAll(PDO::FETCH_ASSOC));

            /* A 2ª RODADA REPETE A ORDEM DA 1ª, então este quadro conta a
               loteria inteira se a ordem tiver sido gravada antes do fim da
               cerimônia: ver a vaga 6 aqui é saber quem levou a 6 lá. Some
               enquanto a posição está na urna. */
            $naUrnaR2 = draftPosicoesNaUrna($pdo, (int)$draftSessionId);
            if ($naUrnaR2) {
                $picks = array_values(array_filter($picks, fn($p) => !isset($naUrnaR2[(int)$p['pick_position']])));
            }

            // Quantas preferências cabem por vaga. Vai pra tela em vez de o JS
            // ter o próprio número: com o valor escrito nos dois lados, mudar
            // aqui deixava a tela recusando a 4ª escolha que o servidor aceita.
            echo json_encode(['success' => true, 'picks' => $picks,
                              'round2_mock_deadline' => $deadline,
                              'max_preferencias' => ROUND2_PREFERENCIAS]);
            break;

        default:
            echo json_encode(['success' => false, 'error' => 'Ação inválida']);
    }
    exit;
}

// ========== POST ==========
if ($method === 'POST') {
    // O corpo ja foi lido no topo (pra decidir a autenticacao); reler o
    // stream depois de consumido nao e garantido em todo servidor.
    $data = $dadosPrevios;
    $action = $data['action'] ?? '';

    switch ($action) {
        // ADMIN: Criar sessão de draft
        case 'create_session':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $seasonId = $data['season_id'] ?? null;
            if (!$seasonId) {
                echo json_encode(['success' => false, 'error' => 'season_id obrigatório']);
                exit;
            }

            $stmtSeason = $pdo->prepare('SELECT league FROM seasons WHERE id = ?');
            $stmtSeason->execute([$seasonId]);
            $seasonData = $stmtSeason->fetch();
            if (!$seasonData) {
                echo json_encode(['success' => false, 'error' => 'Temporada não encontrada']);
                exit;
            }

            $league = $seasonData['league'];

            $stmtCheck = $pdo->prepare('SELECT id FROM draft_sessions WHERE season_id = ?');
            $stmtCheck->execute([$seasonId]);
            if ($stmtCheck->fetch()) {
                echo json_encode(['success' => false, 'error' => 'Já existe uma sessão de draft para esta temporada']);
                exit;
            }

            $stmt = $pdo->prepare('INSERT INTO draft_sessions (season_id, league, total_rounds) VALUES (?, ?, 2)');
            $stmt->execute([$seasonId, $league]);
            $draftSessionId = $pdo->lastInsertId();

            echo json_encode(['success' => true, 'draft_session_id' => $draftSessionId]);
            break;

        // ADMIN: Pôr um time na ordem, na posição pedida. Um time, uma vaga por rodada.
        case 'add_to_order':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $draftSessionId = $data['draft_session_id'] ?? null;
            $teamId = $data['team_id'] ?? null;
            if (!$draftSessionId || !$teamId) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }

            $stmtSession = $pdo->prepare('SELECT * FROM draft_sessions WHERE id = ? AND status = "setup"');
            $stmtSession->execute([$draftSessionId]);
            $session = $stmtSession->fetch();
            if (!$session) {
                echo json_encode(['success' => false, 'error' => 'Sessão não encontrada ou já iniciada']);
                exit;
            }

            $stmtLigaTime = $pdo->prepare('SELECT league FROM teams WHERE id = ?');
            $stmtLigaTime->execute([(int)$teamId]);
            if ((string)$stmtLigaTime->fetchColumn() !== (string)$session['league']) {
                echo json_encode(['success' => false, 'error' => 'Esse time não é da liga deste draft']);
                exit;
            }

            /* UM TIME, UMA VAGA POR RODADA — a mesma trava de set_draft_order.
               Aqui entra o time de ORIGEM da pick, não quem escolhe: o dono é
               resolvido sozinho a partir de `picks`. Em 23/12/2026 a ordem da
               ELITE foi remontada por esta tela repetindo quem escolhia, e 13
               picks da 1ª rodada perderam a vaga. */
            $stmtRep = $pdo->prepare('SELECT MIN(pick_position) FROM draft_order WHERE draft_session_id = ? AND original_team_id = ?');
            $stmtRep->execute([(int)$draftSessionId, (int)$teamId]);
            $jaEsta = (int)($stmtRep->fetchColumn() ?: 0);
            if ($jaEsta > 0) {
                $nomes = draftNomesDosTimes($pdo, [(int)$teamId]);
                echo json_encode(['success' => false, 'error' =>
                    ($nomes[(int)$teamId] ?? 'Esse time') . ' já está na ordem, na ' . $jaEsta . 'ª posição. '
                    . 'Cada time entra uma vez só, na vaga da pick dele. Se a pick foi trocada, '
                    . 'coloque o time de origem: o sistema mostra sozinho quem escolhe.']);
                exit;
            }

            $stmtCount = $pdo->prepare('SELECT COALESCE(MAX(pick_position), 0) as max_pos FROM draft_order WHERE draft_session_id = ?');
            $stmtCount->execute([$draftSessionId]);
            $maxPos = (int)($stmtCount->fetch()['max_pos'] ?? 0);
            $pedida = (int)($data['position'] ?? 0);
            $newPos = ($pedida >= 1 && $pedida <= $maxPos) ? $pedida : $maxPos + 1;

            try {
                $pdo->beginTransaction();
                // Abre espaço de baixo pra cima: há índice único em (sessão, rodada, posição).
                $pdo->prepare('UPDATE draft_order SET pick_position = pick_position + 1
                                WHERE draft_session_id = ? AND pick_position >= ? ORDER BY pick_position DESC')
                    ->execute([(int)$draftSessionId, $newPos]);
                for ($round = 1; $round <= (int)$session['total_rounds']; $round++) {
                    $pdo->prepare(
                        'INSERT INTO draft_order (draft_session_id, team_id, original_team_id, pick_position, round, traded_from_team_id)
                         VALUES (?, ?, ?, ?, ?, NULL)'
                    )->execute([
                        (int)$draftSessionId,
                        (int)$teamId,
                        (int)$teamId,
                        (int)$newPos,
                        (int)$round,
                    ]);
                }
                $pdo->commit();

                recalculateOrderPositions($pdo, (int)$draftSessionId);

                echo json_encode(['success' => true, 'message' => 'Time adicionado']);
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                echo json_encode(['success' => false, 'error' => 'Erro']);
            }
            break;

        // ADMIN: Remover time da ordem (por posição em todas as rodadas)
        case 'remove_from_order':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $pickId = $data['pick_id'] ?? null;
            $draftSessionId = $data['draft_session_id'] ?? null;
            if (!$pickId || !$draftSessionId) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }

            $stmtPick = $pdo->prepare('SELECT pick_position FROM draft_order WHERE id = ?');
            $stmtPick->execute([$pickId]);
            $pick = $stmtPick->fetch();
            if (!$pick) {
                echo json_encode(['success' => false, 'error' => 'Pick não encontrada']);
                exit;
            }

            $pdo->prepare('DELETE FROM draft_order WHERE draft_session_id = ? AND pick_position = ?')->execute([(int)$draftSessionId, (int)$pick['pick_position']]);

            recalculateOrderPositions($pdo, (int)$draftSessionId);

            echo json_encode(['success' => true, 'message' => 'Time removido']);
            break;

        // ADMIN: Limpar ordem
        case 'clear_order':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $draftSessionId = $data['draft_session_id'] ?? null;
            if (!$draftSessionId) {
                echo json_encode(['success' => false, 'error' => 'draft_session_id obrigatório']);
                exit;
            }

            $pdo->prepare('DELETE FROM draft_order WHERE draft_session_id = ?')->execute([(int)$draftSessionId]);
            echo json_encode(['success' => true, 'message' => 'Ordem limpa']);
            break;

        // ADMIN: Excluir sessão de draft
        case 'delete_session':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $draftSessionId = $data['draft_session_id'] ?? null;
            if (!$draftSessionId) {
                echo json_encode(['success' => false, 'error' => 'draft_session_id obrigatório']);
                exit;
            }

            try {
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM draft_order WHERE draft_session_id = ?')->execute([(int)$draftSessionId]);
                $pdo->prepare('DELETE FROM draft_sessions WHERE id = ?')->execute([(int)$draftSessionId]);
                $pdo->commit();
                echo json_encode(['success' => true, 'message' => 'Sessão excluída']);
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                echo json_encode(['success' => false, 'error' => 'Erro']);
            }
            break;

        // ADMIN: Calcula (sem gravar) a ordem de draft via loteria ponderada — só ELITE.
        // Usa a classificação da temporada ELITE anterior à do draft_session informado.
        // Não escreve nada; o admin confirma chamando 'set_draft_order' com o resultado.
        case 'run_lottery':
            /* A PRÉVIA É PÚBLICA, O SORTEIO NÃO.
               Quem está na loteria quer ver a própria chance antes da
               cerimônia, e essa informação é a mesma que o comunicado da liga
               anuncia — esconder dos GMs só fazia com que a pergunta chegasse
               por mensagem. Sortear, esse sim, continua sendo do admin: é o
               ato que define o draft. */
            $apenasPreview = !empty($data['preview']);

            /* SIMULAÇÃO: sortear sem que o sorteio conte.
               A cerimônia inteira roda dentro do navegador de quem pediu, e
               este endpoint não escreve uma linha sequer no banco — quem
               aplica a ordem ao draft é o "Confirmar", que é outra ação e
               continua sendo do admin. Por isso a simulação pode ficar
               aberta: ela não tem como mudar nada pra ninguém.

               Serve pra ensaiar a cerimônia antes do dia e pra qualquer GM
               entender o modelo mexendo nele, em vez de ler a regra. */
            $simulacao = !empty($data['simulacao']);
            if (!$isAdmin && !$apenasPreview && !$simulacao) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }
            // Ordem e grupos provisórios valem na prévia e na simulação —
            // no sorteio que vale, manda o que está gravado.
            $aceitaProvisorio = $apenasPreview || $simulacao;

            // Ligas que o GM logado administra (a loteria é por liga do GM).
            $myLeagues = array_values(array_intersect(['ELITE', 'NEXT', 'RISE', 'ROOKIE'], getAdminLeagues($pdo, (int)$user['id'])));

            $draftSessionId = $data['draft_session_id'] ?? null;
            if (!$draftSessionId) {
                echo json_encode(['success' => false, 'error' => 'draft_session_id obrigatório']);
                exit;
            }

            $stmtDS = $pdo->prepare('SELECT * FROM draft_sessions WHERE id = ?');
            $stmtDS->execute([(int)$draftSessionId]);
            $lotterySession = $stmtDS->fetch();
            if (!$lotterySession) {
                echo json_encode(['success' => false, 'error' => 'Sessão de draft não encontrada']);
                exit;
            }
            if (!in_array($lotterySession['league'], ['ELITE', 'NEXT', 'RISE', 'ROOKIE'], true)) {
                echo json_encode(['success' => false, 'error' => 'A loteria está disponível para ELITE, NEXT, RISE e ROOKIE']);
                exit;
            }
            // O GM só pode SORTEAR a loteria da(s) liga(s) que administra.
            // Ver a prévia é outra coisa: basta ser da liga.
            if (!$apenasPreview && !$simulacao && !in_array($lotterySession['league'], $myLeagues, true)) {
                echo json_encode(['success' => false, 'error' => 'Você não administra a liga desta sessão de draft']);
                exit;
            }

            $stmtUpcoming = $pdo->prepare('SELECT season_number FROM seasons WHERE id = ?');
            $stmtUpcoming->execute([(int)$lotterySession['season_id']]);
            $upcomingSeasonNumber = $stmtUpcoming->fetchColumn();
            if ($upcomingSeasonNumber === false) {
                echo json_encode(['success' => false, 'error' => 'Temporada do draft não encontrada']);
                exit;
            }
            /* A CLASSIFICAÇÃO QUE MANDA É A ÚLTIMA LANÇADA — não "a temporada
               anterior à do draft".

               Antes a conta era season_number - 1, e isso amarrava a loteria
               ao AVANÇO da temporada: enquanto a liga não avançasse, a sessão
               de draft ainda era da temporada corrente e a busca caía na
               classificação de dois anos atrás, ou em nenhuma. Na prática só
               dava pra sortear depois de avançar, que é um passo que acontece
               dias depois de a campanha terminar.

               Agora vale a temporada mais recente da liga QUE TENHA posição
               registrada, com o número menor ou igual ao do draft. Os dois
               fluxos passam a funcionar:
                 · avançou     → a sessão é da N+1 e a última lançada é a N;
                 · não avançou → a sessão é da N   e a última lançada é a N.

               O teto (<=) existe pra uma loteria antiga, reaberta, não
               enxergar a campanha de uma temporada que veio depois dela. */
            /* A classificação vem da SPRINT ATUAL. A liga recomeça a cada
               sprint com outros times e outra numeração — buscar só pelo
               número da temporada alcançava a campanha de uma edição
               encerrada e montava a loteria em cima dela. */
            $stmtStandingsSeason = $pdo->prepare("
                SELECT s.id, s.season_number
                  FROM seasons s
                 WHERE s.league = ?
                   AND s.sprint_id = ?
                   AND s.season_number <= ?
                   AND EXISTS (SELECT 1 FROM season_standings ss WHERE ss.season_id = s.id)
              ORDER BY s.season_number DESC, s.id DESC
                 LIMIT 1");
            $stmtStandingsSeason->execute([
                $lotterySession['league'],
                loteriaSprintAtiva($pdo, $lotterySession['league']) ?? 0,
                (int)$upcomingSeasonNumber,
            ]);
            $standingsRow = $stmtStandingsSeason->fetch(PDO::FETCH_ASSOC);
            if (!$standingsRow) {
                echo json_encode(['success' => false,
                    'error' => 'A ' . $lotterySession['league'] . ' ainda não tem posições registradas. '
                             . 'Lance a classificação no registro de pontuação da temporada.']);
                exit;
            }
            $standingsSeasonId     = (int)$standingsRow['id'];
            $standingsSeasonNumber = (int)$standingsRow['season_number'];

            loteriaGarantirColunas($pdo);

            // Posição é por conferência (1..16 em cada). COALESCE cobre standings legados
            // sem conferência, caindo na conferência atual do time.
            $stmtST = $pdo->prepare('
                SELECT ss.team_id, ss.position, COALESCE(ss.conference, t.conference) AS conference,
                       ss.wins, ss.points_for, ss.points_against, ss.overall_position,
                       ss.draft_tail_position, ss.lottery_group,
                       CONCAT(t.city," ",t.name) AS team_name, t.photo_url
                FROM season_standings ss
                JOIN teams t ON t.id = ss.team_id
                WHERE ss.season_id = ?
                ORDER BY ss.position ASC
            ');
            $stmtST->execute([(int)$standingsSeasonId]);
            $allStandings = $stmtST->fetchAll(PDO::FETCH_ASSOC);
            if (!$allStandings) {
                // Não fala mais em "temporada anterior": a classificação usada
                // é a última lançada, que pode ser a da própria temporada do
                // draft quando a liga ainda não avançou.
                echo json_encode(['success' => false, 'error' => 'Não há "Posições" registradas na temporada nº ' . $standingsSeasonNumber . '.']);
                exit;
            }

            // Playoff = top 8 de CADA conferência (conta as duas). Elegíveis à loteria = o resto.
            $PLAYOFF_PER_CONF = 8;
            $byConf = [];
            foreach ($allStandings as $row) {
                $conf = $row['conference'] ?: 'UNICA';
                $byConf[$conf][] = $row;
            }
            foreach ($byConf as $conf => &$list) {
                usort($list, fn($a, $b) => (int)$a['position'] <=> (int)$b['position']);
            }
            unset($list);

            $teamNames = [];
            $teamConf = [];
            $teamPhoto = [];
            $teamPos = [];    // posição dentro da conferência (1 = melhor)
            $teamWins = [];   // vitórias — base antiga do ranking de "pior campanha"
            $teamOverall = []; // ordem geral declarada (17º em diante); null quando não existe
            $teamTail = [];   // ordem de escolha entre os classificados (1 = pica primeiro); null quando não existe
            $teamGrupo = [];  // grupo de loteria declarado pelo admin (1..4); ausente quando não declarado
            $teamPdiff = [];  // saldo de pontos, desempate
            $eligible = [];
            $playoffRows = [];
            foreach ($byConf as $conf => $list) {
                $cut = min($PLAYOFF_PER_CONF, count($list));
                foreach ($list as $idx => $row) {
                    $tid = (int)$row['team_id'];
                    $teamNames[$tid] = $row['team_name'];
                    $teamConf[$tid] = $conf === 'UNICA' ? '' : $conf;
                    $teamPhoto[$tid] = (!empty($row['photo_url']) && trim($row['photo_url']) !== '') ? $row['photo_url'] : '/img/default-team.png';
                    $teamPos[$tid] = (int)$row['position'];
                    $teamWins[$tid] = isset($row['wins']) ? (int)$row['wins'] : 0;
                    $teamOverall[$tid] = isset($row['overall_position']) && $row['overall_position'] !== null
                        ? (int)$row['overall_position'] : null;
                    $teamTail[$tid] = isset($row['draft_tail_position']) && $row['draft_tail_position'] !== null
                        ? (int)$row['draft_tail_position'] : null;
                    if (isset($row['lottery_group']) && $row['lottery_group'] !== null) {
                        $teamGrupo[$tid] = (int)$row['lottery_group'];
                    }
                    $teamPdiff[$tid] = (int)($row['points_for'] ?? 0) - (int)($row['points_against'] ?? 0);
                    if ($idx < $cut) {
                        $playoffRows[] = $row;
                    } else {
                        $eligible[] = $row;
                    }
                }
            }
            /*
             * TEMPORADA QUE NINGUÉM JOGOU: LOTERIA LIMPA.
             *
             * O modelo 3-2-1 pressupõe uma campanha disputada — é dela que
             * saem "os 3 piores", "o 4º ao 10º" e quem foi pro playoff. Numa
             * temporada que ainda não rolou não há nada disso, e o que sobra
             * pra ordenar não diz nada sobre mérito.
             *
             * O SINAL É O PLAYOFF REGISTRADO, e não as vitórias.
             *
             * A primeira versão olhava `wins`, `overall_position` e
             * `draft_tail_position`. Nenhum dos três serve: vitória não é
             * cadastrada na FBA (fica zerada em toda liga, sempre), e os
             * outros dois só aparecem quando o admin ajusta a ordem na mão.
             * Com esse critério, a ELITE T1 — jogada, com campeão, MVP e
             * NBA Cup — era classificada como "ninguém jogou", e a próxima
             * loteria dela ia sortear ignorando a campanha.
             *
             * `playoff_results` é o que separa de verdade: ele nasce quando a
             * pontuação da temporada é registrada até o fim. A ordem que o
             * admin define no card Pontuação continua mandando — ela vive em
             * `position`, e é por ela que o desempate cai quando não há
             * vitória cadastrada.
             */
            /* A conta é UMA SÓ, e mora em loteriaTemporadaFoiJogada().
               Estava duplicada aqui: o teste da loteria já aceitava a
               classificação lançada como prova de que a temporada aconteceu,
               e o sorteio de verdade continuava exigindo playoff registrado.
               Duas respostas pra mesma pergunta é a receita de a simulação
               dizer uma coisa e o sorteio fazer outra. */
            $semCampanha = true;
            try {
                require_once dirname(__DIR__) . '/backend/loteria_grupos.php';
                if (loteriaTemporadaFoiJogada($pdo, (int)$standingsSeasonId)) $semCampanha = false;
            } catch (Throwable $e) {
                // Sem conseguir ler, o mais seguro é assumir que jogou: manter
                // o 3-2-1 erra menos que zerar as chances de todo mundo.
                error_log('[loteria/semCampanha] ' . $e->getMessage());
                $semCampanha = false;
            }
            if ($semCampanha && $playoffRows) {
                $eligible = array_merge($eligible, $playoffRows);
                $playoffRows = [];
            }

            $playoffTeamIds = array_map(fn($r) => (int)$r['team_id'], $playoffRows);

            /* SEM A ORDEM GERAL, O SORTEIO NÃO ACONTECE.
             *
             * A ordem geral é o único jeito de comparar um time do Leste com
             * um do Oeste: os dois têm um 14º, e só ela diz qual dos dois fez
             * a campanha pior. Sem ela os grupos de bolinhas saem da posição
             * dentro da conferência — um resultado plausível e errado.
             *
             * Foi o que aconteceu na ROOKIE em 27/09/2026. Lançar a pontuação
             * da temporada apagou a ordem declarada (corrigido em
             * api/seasons.php), o sorteio rodou assim mesmo e pôs o Milwaukee,
             * 27º geral, entre os três piores no lugar do New Orleans, 29º. A
             * loteria foi ao ar e quem achou o erro foi um GM, pela tela.
             *
             * Aquela correção impede o apagamento. Esta impede o resto: se a
             * ordem sumir por qualquer outro caminho, o sorteio PARA e diz o
             * que falta, em vez de inventar uma ordem a partir do que sobrou.
             * Um erro que aparece é um erro que se conserta; este não aparecia.
             *
             * Cobra só de quem está na loteria: quem foi ao playoff não tem
             * ordem geral e não precisa ter. E vale só no sorteio de verdade —
             * prévia e simulação seguem livres, que é onde o admin descobre o
             * que ainda falta preencher.
             *
             * Temporada que ninguém jogou fica de fora: lá a loteria é limpa
             * de propósito, todo mundo é elegível e não há campanha nenhuma
             * pra ordenar. Cobrar ordem geral ali travaria um sorteio correto.
             */
            if (!$apenasPreview && !$simulacao && !$semCampanha) {
                $semOrdemGeral = [];
                foreach ($eligible as $rowEleg) {
                    if (($rowEleg['overall_position'] ?? null) === null) {
                        $semOrdemGeral[] = (string)($rowEleg['team_name'] ?? ('#' . $rowEleg['team_id']));
                    }
                }
                if ($semOrdemGeral) {
                    $quantos = count($semOrdemGeral);
                    $lista = implode(', ', array_slice($semOrdemGeral, 0, 6))
                           . ($quantos > 6 ? ' e mais ' . ($quantos - 6) : '');
                    echo json_encode(['success' => false,
                        'error' => "Loteria não sorteada: {$quantos} time(s) da loteria estão sem a ordem geral da "
                                 . "campanha ({$lista}). Sem ela não dá pra saber quem foi pior entre as duas "
                                 . "conferências, e os grupos de bolinhas sairiam errados. Abra o card Pontuação, "
                                 . "confira a ordem dos que ficaram fora do playoff, salve, e sorteie de novo."]);
                    exit;
                }
            }

            /* ORDEM PROVISÓRIA DA PRÉVIA.
               O admin reordena o quadro na tela da loteria e precisa ver o
               efeito nos grupos antes de gravar — mover um time do 4º pro 2º
               pior o tira do grupo de 3 bolinhas e põe no de 2, e isso tem
               que aparecer na hora.

               A lista chega na ordem do quadro (pior campanha primeiro) e
               vira uma ordem geral em memória, seguindo a convenção do
               registro da temporada: número MAIOR = campanha pior. Só os
               elegíveis entram, e só se vierem todos — uma lista pela metade
               montaria grupos a partir de um retrato incompleto.

               Vale SÓ na prévia. No sorteio de verdade manda o que está
               gravado: senão uma aba esquecida aberta sortearia por uma
               ordem que ninguém confirmou. */
            if ($aceitaProvisorio && !empty($data['ordem']) && is_array($data['ordem'])) {
                $idsElegiveis = array_flip(array_map(fn($r) => (int)$r['team_id'], $eligible));
                $ordemProv = [];
                foreach ($data['ordem'] as $tidProv) {
                    $tidProv = (int)$tidProv;
                    if (isset($idsElegiveis[$tidProv]) && !in_array($tidProv, $ordemProv, true)) {
                        $ordemProv[] = $tidProv;
                    }
                }
                if (count($ordemProv) === count($eligible)) {
                    $topoProv = count($ordemProv);
                    foreach ($ordemProv as $iProv => $tidProv) {
                        $teamOverall[$tidProv] = $topoProv - $iProv;
                    }
                }
            }

            // Pool de loteria: pior pro melhor (posição maior = pior), interleaviando conferências.
            usort($eligible, fn($a, $b) => (int)$b['position'] <=> (int)$a['position']);

            // Cauda de playoff no draft: quem foi menos longe pica antes; campeão pica por último.
            // Usa playoff_results (o quão longe foi) quando existir; desempata por pior posição.
            $poScore = ['first_round' => 1, 'second_round' => 2, 'conference_final' => 3, 'runner_up' => 4, 'champion' => 5];
            $poRank = [];
            $stmtPO = $pdo->prepare('SELECT team_id, position FROM playoff_results WHERE season_id = ?');
            $stmtPO->execute([(int)$standingsSeasonId]);
            foreach ($stmtPO->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $poRank[(int)$r['team_id']] = $poScore[$r['position']] ?? 0;
            }
            /* ORDEM PROVISÓRIA DA CAUDA (só prévia), mesma ideia da loteria.
               Aqui o motivo é outro: entre dois times que caíram na mesma
               fase, playoff_results não distingue quem foi mais longe, e a
               diferença entre a pick 31 e a 32 vira um empate resolvido por
               posição de conferência. O admin desempata na mão. */
            if ($aceitaProvisorio && !empty($data['ordem_playoff']) && is_array($data['ordem_playoff'])) {
                $idsPlayoff = array_flip($playoffTeamIds);
                $caudaProv = [];
                foreach ($data['ordem_playoff'] as $tidCauda) {
                    $tidCauda = (int)$tidCauda;
                    if (isset($idsPlayoff[$tidCauda]) && !in_array($tidCauda, $caudaProv, true)) {
                        $caudaProv[] = $tidCauda;
                    }
                }
                if (count($caudaProv) === count($playoffRows)) {
                    foreach ($caudaProv as $iCauda => $tidCauda) $teamTail[$tidCauda] = $iCauda + 1;
                }
            }

            /* A ordem declarada manda quando existe: ela é a única que separa
               dois times que playoff_results empata. Sem ela, vale o critério
               de sempre — quem foi menos longe pica antes, campeão por último. */
            /* A ORDEM GERAL DO CARD PONTUAÇÃO manda na cauda (16/09/2026): ela
               vai do 1º ao último, e quem terminou pior escolhe antes. Só vale
               com a ordem dos classificados COMPLETA — metade numerada e metade
               no critério antigo misturaria duas réguas na mesma fila. A
               ordem ajustada na tela da loteria (draft_tail_position) continua
               ganhando dela, porque é um desempate feito depois, de propósito. */
            $caudaTemOrdemGeral = $playoffRows && !array_filter($playoffRows,
                fn($r) => ($teamOverall[(int)$r['team_id']] ?? null) === null);
            usort($playoffRows, function ($a, $b) use ($poRank, $teamTail, $teamOverall, $caudaTemOrdemGeral) {
                $ta = $teamTail[(int)$a['team_id']] ?? null;
                $tb = $teamTail[(int)$b['team_id']] ?? null;
                if ($ta !== null && $tb !== null && $ta !== $tb) return $ta <=> $tb;

                if ($caudaTemOrdemGeral) {
                    $oa = $teamOverall[(int)$a['team_id']];
                    $ob = $teamOverall[(int)$b['team_id']];
                    if ($oa !== $ob) return $ob <=> $oa;   // número maior = pior = escolhe antes
                }

                $ra = $poRank[(int)$a['team_id']] ?? 0;
                $rb = $poRank[(int)$b['team_id']] ?? 0;
                if ($ra !== $rb) return $ra <=> $rb;
                return (int)$b['position'] <=> (int)$a['position'];
            });
            $playoffTail = array_map(fn($r) => (int)$r['team_id'], $playoffRows);

            $n = count($eligible);
            $adjustments = [];
            $balls = [];

            /* ── Loteria 3-2-1 ──
               Quem ficou fora do playoff entra no sorteio, dividido em quatro
               grupos com 2, 3, 2 e 1 bolinhas. Quem monta os grupos e quem
               calcula as chances é backend/loteria_grupos.php — a mesma regra
               que o /loteria do WhatsApp responde, pra não existir uma chance
               no site e outra no grupo. */
            $GROUP_META = LOTERIA_GRUPOS_META;

            /* "PIOR CAMPANHA" DA LIGA.
               A ordem geral declarada no registro da temporada manda: ela é
               uma lista única do 17º em diante, então diz sem ambiguidade
               quem terminou atrás de quem — inclusive entre times de
               conferências diferentes. Número MAIOR = pior campanha.

               Só quando ela não existe (temporada antiga, ou classificação
               lançada antes deste campo) é que vale o critério velho:
               vitórias, saldo e posição de conferência. E ele é frágil de
               propósito conhecido — desde que vitórias saíram do cadastro,
               ficam todas em zero e o desempate cai na posição, que empata
               o 15º de um lado com o 15º do outro. Foi exatamente isso que
               colocou dois times de mesma colocação em grupos de bolinhas
               diferentes. */
            $badness = function ($aTid, $bTid) use ($teamWins, $teamPdiff, $teamPos, $teamOverall) {
                $oa = $teamOverall[$aTid] ?? null;
                $ob = $teamOverall[$bTid] ?? null;
                if ($oa !== null && $ob !== null && $oa !== $ob) return $ob <=> $oa;

                if ($teamWins[$aTid] !== $teamWins[$bTid]) return $teamWins[$aTid] <=> $teamWins[$bTid];
                if ($teamPdiff[$aTid] !== $teamPdiff[$bTid]) return $teamPdiff[$aTid] <=> $teamPdiff[$bTid];
                return $teamPos[$bTid] <=> $teamPos[$aTid]; // posição maior = pior
            };

            $eligibleIds = array_map(fn($r) => (int)$r['team_id'], $eligible);

            /* GRUPO DECLARADO PROVISÓRIO (só prévia), como a ordem.
               Trocar a tag de um time muda o tamanho do grupo, o total de
               bolinhas e portanto a chance de TODO MUNDO — então o card
               precisa ser recalculado no mesmo instante, e não depois de
               gravar. */
            if ($aceitaProvisorio && isset($data['grupos']) && is_array($data['grupos'])) {
                $idsElegiveisG = array_flip($eligibleIds);
                foreach ($data['grupos'] as $tidG => $gG) {
                    $tidG = (int)$tidG;
                    $gG   = (int)$gG;
                    if (!isset($idsElegiveisG[$tidG])) continue;
                    if ($gG >= 1 && $gG <= 4) $teamGrupo[$tidG] = $gG;
                    else unset($teamGrupo[$tidG]);   // 0 = volta pro automático
                }
            }

            $declarados = array_intersect_key($teamGrupo, array_flip($eligibleIds));
            $groupOf = loteriaDistribuirGrupos($eligibleIds, $teamPos, $declarados, $badness);

            // Os 3 piores, que o piso de proteção usa mais abaixo. Sem
            // campanha não existem "3 piores": a proteção não tem de quem
            // proteger, e travar picks pelos primeiros da lista seria
            // premiar a ordem de cadastro de novo.
            $group1 = $semCampanha
                ? []
                : array_values(array_filter($eligibleIds, fn($t) => ($groupOf[$t] ?? 2) === 1));

            foreach ($eligibleIds as $tid) {
                // Mesma urna pra todo mundo quando ninguém jogou: um grupo
                // com mais bolinhas só faz sentido se alguém fez por merecer.
                $g = $groupOf[$tid] ?? 2;
                $balls[$tid] = $semCampanha ? 1 : $GROUP_META[$g]['balls'];
            }
            $totalBalls = array_sum($balls);
            // As chances saem da urna que existe, não de números fixos por grupo.
            $odds = loteriaOdds($balls);

            /* MODO PRÉVIA: monta tudo e NÃO sorteia.
               A tela da loteria precisa mostrar quem entra, em que grupo e
               com quantas bolinhas, ANTES de alguém apertar o botão. Chamar o
               sorteio pra isso seria pior que inútil: cada vez que a página
               abrisse sairia uma ordem diferente, e a de verdade seria só a
               última — o admin veria um resultado que não vale.

               Na prévia a ordem exibida é a NATURAL (pior campanha primeiro),
               que é a que existe antes de qualquer bolinha rolar.

               $apenasPreview já foi decidido lá em cima, junto da permissão:
               é ele que separa quem pode olhar de quem pode sortear. */

            /* ESCOLHAS QUE JÁ SAÍRAM.
               Quando parte da cerimônia já aconteceu — e o registro dela veio
               do ajuste manual, porque um sorteio se perdeu antes de existir
               transmissão —, esses times não voltam pra urna. O sorteio cobre
               só as posições que sobraram, entre quem sobrou.

               Chega como {posição: team_id}; posição 1 é a primeira escolha. */
            $jaSaiu = [];
            if (!empty($data['ja_saiu']) && is_array($data['ja_saiu'])) {
                foreach ($data['ja_saiu'] as $posFixa => $tidFixo) {
                    $posFixa = (int)$posFixa;
                    $tidFixo = (int)$tidFixo;
                    if ($posFixa >= 1 && isset($balls[$tidFixo])) $jaSaiu[$posFixa] = $tidFixo;
                }
            }

            /* A URNA TEM QUE DESCREVER O QUE ESTÁ NO BANCO.
             *
             * A urna fecha no salvar da classificação e nada depois a muda.
             * Só que a tela e o /loteria recalculam as chances ao vivo — então
             * quem marca um grupo DEPOIS passa a ler uma coisa e a sortear
             * outra, e as duas versões convivem sem ninguém notar.
             *
             * Foi o que custou caro na ROOKIE em 27/09/2026: a classificação
             * foi regravada depois de a urna fechar, a tela passou a mostrar
             * bolinhas que o sorteio nunca usou, e a liga anulou um sorteio
             * que estava certo por causa dessa diferença.
             *
             * Aqui o sorteio para e diz exatamente quem mudou. Quem quiser a
             * urna nova apaga a travada desta temporada e salva de novo; o que
             * não pode é revelar por uma urna que a tela já não descreve.
             */
            if (!$apenasPreview && !$simulacao) {
                /* SEM URNA FECHADA, NÃO SE SORTEIA.
                 *
                 * A urna fecha quando a classificação da temporada é salva.
                 * Se ela não foi salva, não há urna — e até 25/11/2026 o
                 * sorteio não reclamava: a busca por "a última classificação
                 * lançada desta edição" simplesmente caía na temporada
                 * ANTERIOR e montava um quadro inteiro em cima dela.
                 *
                 * Foi o que aconteceu na ELITE naquele dia. O sorteio rodou
                 * antes de a campanha da temporada 14 ser lançada, pegou a da
                 * 13, e a cerimônia foi ao ar com o New Orleans Voodoos — 1º
                 * do Oeste — sorteado na loteria, e o México City Catrinas,
                 * pior time da liga, sentado na pick 27. As duas metades do
                 * quadro, loteria e cauda, descreviam o ano passado.
                 *
                 * O erro não dava sinal nenhum: a ordem saía coerente, com os
                 * 16 times certos PARA AQUELA temporada. Só quem conhecia a
                 * campanha percebia.
                 *
                 * A trava das bolinhas, logo abaixo, não pegava isto: ela
                 * compara com a urna gravada, e aqui o problema é não existir
                 * urna nenhuma. Este é o ponto cego dela.
                 *
                 * Prévia e simulação seguem livres — é lá que se ensaia antes
                 * de a campanha ser lançada, e nada do que sai delas vale.
                 */
                if (loteriaOrdemTravada($pdo, (int)$lotterySession['season_id']) === null) {
                    $mesma = $standingsSeasonNumber === (int)$upcomingSeasonNumber;
                    echo json_encode(['success' => false,
                        'error' => 'Loteria não sorteada: a classificação da temporada nº ' . (int)$upcomingSeasonNumber
                                 . ' ainda não foi salva, então a urna desta loteria nunca foi fechada.'
                                 . ($mesma
                                     ? ' '
                                     : ' Sem ela o sorteio cairia na classificação da temporada nº '
                                       . $standingsSeasonNumber . ', que é a da campanha anterior — a loteria '
                                       . 'sairia inteira do ano passado, loteria e cauda. ')
                                 . 'Abra o card Pontuação, salve a classificação desta temporada, e sorteie.']);
                    exit;
                }

                $divergentes = loteriaUrnaDivergente($pdo, (int)$lotterySession['season_id'], $balls);
                if ($divergentes) {
                    $linhas = [];
                    foreach (array_slice($divergentes, 0, 6, true) as $tidDiv => $d) {
                        $linhas[] = ($teamNames[$tidDiv] ?? ('#' . $tidDiv))
                                  . ": a urna usou {$d['antes']}, hoje seriam {$d['agora']}";
                    }
                    echo json_encode(['success' => false,
                        'error' => 'Loteria não sorteada: as bolinhas mudaram depois que a urna foi fechada. '
                                 . implode('; ', $linhas)
                                 . (count($divergentes) > 6 ? '; e mais ' . (count($divergentes) - 6) : '')
                                 . '. A urna é fechada quando a classificação é salva e não muda depois — '
                                 . 'mexer em grupo agora altera só o que a tela mostra, não o sorteio. '
                                 /* Esta frase dizia "refaça o salvamento da classificação", e isso
                                    NÃO funciona: a urna é gravada com INSERT IGNORE, então salvar de
                                    novo não reabre nada e o sorteio continua bloqueado pelo mesmo
                                    motivo. Mandar o admin repetir um passo que não faz efeito foi o
                                    que travou a ELITE em 25/11/2026. Quem reabre a urna é o Refazer
                                    sorteio, que guarda a ordem antiga no histórico antes. */
                                 . 'Para valer a urna de hoje, use "Refazer sorteio" em /marcos-dev.php — '
                                 . 'salvar a classificação de novo não reabre a urna.']);
                    exit;
                }
            }

            // Sorteio ponderado SEM reposição para TODAS as posições da loteria (não só o top-4).
            $pool = $balls;
            foreach ($jaSaiu as $tidFixo) unset($pool[$tidFixo]);   // fora da urna
            $drawOrder = [];

            /* A URNA JÁ FOI FECHADA NO SALVAR DA TEMPORADA REGULAR.
               Havendo ordem travada, a cerimônia REVELA em vez de sortear: a
               ordem existe desde aquele clique, e nada depois dela a muda —
               corrigir posição, mexer em grupo, refazer as chances. Vale só
               no sorteio de verdade; prévia e simulação continuam sorteando
               na hora, que é o que faz delas ensaio.
               @see loteriaTravarOrdem, em backend/loteria_grupos.php */
            $ordemTravada = (!$apenasPreview && !$simulacao)
                ? loteriaOrdemTravada($pdo, (int)$lotterySession['season_id'])
                : null;
            if ($ordemTravada) {
                // Só quem está na urna hoje, e na ordem travada. Quem entrou
                // ou saiu da liga depois da trava não pode quebrar a lista:
                // os que faltam entram no fim, sorteados entre si.
                foreach ($ordemTravada as $tidTravado) {
                    if (isset($pool[$tidTravado])) { $drawOrder[] = $tidTravado; unset($pool[$tidTravado]); }
                }
            }

            while (!$apenasPreview && !empty($pool)) {
                $sum = array_sum($pool);
                $rand = mt_rand(1, max(1, $sum));
                $cum = 0;
                $winner = null;
                foreach ($pool as $tid => $w) {
                    $cum += $w;
                    if ($rand <= $cum) { $winner = (int)$tid; break; }
                }
                if ($winner === null) { $winner = (int)array_key_last($pool); }
                $drawOrder[] = $winner;
                unset($pool[$winner]);
            }

            // Piso de proteção: os 3 piores (G1) não podem cair além da pick 12.
            // Se algum caiu, troca com a vaga mais funda dentro do top-12 que não seja de outro G1.
            $FLOOR_CAP = 11; // índice 0-based da pick 12

            /* A ORDEM DE ATENDIMENTO É SORTEADA, e não é detalhe.
               Quem é atendido primeiro fica com a vaga mais funda do top-12,
               porque a busca começa na 12 e sobe. Percorrendo $group1 na
               ordem em que ele vem — pior campanha primeiro —, o pior time
               da liga terminava na pick 12 em 32% dos sorteios contra 20% do
               terceiro pior, com exatamente as mesmas bolinhas. A proteção
               punia mais quem ela existe pra proteger.

               Sorteando a ordem, os três dividem as vagas 10, 11 e 12 em pé
               de igualdade. */
            $ordemProtecao = $group1;
            shuffle($ordemProtecao);
            foreach ($ordemProtecao as $tid) {
                $idx = array_search($tid, $drawOrder, true);
                if ($idx !== false && $idx > $FLOOR_CAP) {
                    for ($j = $FLOOR_CAP; $j >= 0; $j--) {
                        if (!in_array($drawOrder[$j], $group1, true)) {
                            $swap = $drawOrder[$j];
                            $drawOrder[$j] = $tid;
                            $drawOrder[$idx] = $swap;
                            $adjustments[] = ($teamNames[$tid] ?? "Time #$tid") . ' foi protegido(a) pelo piso: como está entre os 3 piores, não pode cair além da pick 12.';
                            break;
                        }
                    }
                }
            }

            /* AS TRAVAS ANTITANKING (Art. 25), depois do piso e antes de
               recolocar quem já saiu.
               Depois do piso porque as duas mexem na mesma lista e o piso é
               garantia de quem está embaixo — se rodasse por último, desfaria
               a trava. Antes da recolocação porque escolha já revelada não se
               mexe. @see backend/loteria_travas.php */
            require_once __DIR__ . '/../backend/loteria_travas.php';
            /* Quem é o DONO de cada vaga hoje. $pickOwner, que responde isso
               mais abaixo, só é montado depois daqui — e sem o mapa a trava
               trataria toda vaga como própria, pegando justamente em quem
               vendeu a pick, que é o contrário do que o edital manda. */
            $donoDaVaga = [];
            try {
                $anoTrava = draftAnoDasPicks($pdo, (int)$lotterySession['season_id']);
                if ($anoTrava > 0) {
                    $stDono = $pdo->prepare("SELECT p.original_team_id, p.team_id
                                               FROM picks p JOIN teams t ON t.id = p.original_team_id
                                              WHERE t.league = ? AND p.round = '1'
                                                AND CAST(p.season_year AS UNSIGNED) = ?");
                    $stDono->execute([$lotterySession['league'], $anoTrava]);
                    foreach ($stDono->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $donoDaVaga[(int)$r['original_team_id']] = (int)$r['team_id'];
                    }
                }
            } catch (Throwable $e) {
                error_log('[loteria-travas] donos das vagas: ' . $e->getMessage());
            }
            $comTravas = loteriaAplicarTravas($pdo, (string)$lotterySession['league'],
                                              $drawOrder, $donoDaVaga, $teamNames,
                                              $draftSessionId ?? null);
            $drawOrder   = $comTravas['ordem'];
            $adjustments = array_merge($adjustments, $comTravas['avisos']);

            /* Os que já saíram voltam pras posições onde saíram, e o que foi
               sorteado agora preenche o que sobrou, na ordem em que saiu da
               urna. Feito depois do piso: quem já estava numa posição não é
               protegido de novo — aquela escolha já aconteceu. */
            if ($jaSaiu && !$apenasPreview) {
                $sorteados = $drawOrder;
                $drawOrder = [];
                $total = count($eligibleIds);
                for ($p = 1; $p <= $total; $p++) {
                    $drawOrder[] = $jaSaiu[$p] ?? array_shift($sorteados);
                }
                $drawOrder = array_values(array_filter($drawOrder, fn($t) => $t !== null));
            }

            // Na prévia, o que aparece é a ordem natural — pior campanha
            // primeiro. É o retrato de antes do sorteio, e é o que faz o
            // "subiu/caiu" ter contra o que ser medido depois.
            if ($apenasPreview) {
                $drawOrder = $eligibleIds;
                usort($drawOrder, $badness);
            }

            $lotteryPortion = $drawOrder;
            $finalOrderIds = array_merge($lotteryPortion, $playoffTail);

            // Ordem "natural" (sem sorteio): loteria em ordem de pior campanha, depois a cauda de playoff.
            // Serve pra medir quanto cada time subiu/caiu com a loteria.
            $naturalLottery = $eligibleIds;
            usort($naturalLottery, $badness);
            $naturalOrderIds = array_merge($naturalLottery, $playoffTail);
            $expectedSlot = [];
            foreach ($naturalOrderIds as $i => $tid) {
                $expectedSlot[(int)$tid] = $i + 1;
            }

            $eligibleCount = count($eligible);

            // ── Dono atual das picks de 1ª rodada do ano do draft (swaps/trocas) ──
            // O slot é definido pela campanha do time de origem, mas quem escolhe é
            // o dono atual da pick. Convenção NBA: "Dono (via ORI)".
            /*
             * O ANO SAI DE draftAnoDasPicks, e não de uma conta local.
             *
             * A conta que morava aqui (start_year + season_number − 1) dá o ano
             * da TEMPORADA, que nem sempre é o ano das PICKS: na NEXT ela dava
             * 2016 e as picks começam em 2017; no ROOKIE dava 2025 e elas estão
             * em 2026. Sem picks no ano, $pickOwner ficava vazio e a loteria
             * mostrava todo mundo como dono da própria — 12 picks trocadas na
             * NEXT e 14 no ROOKIE apareciam sem o "via", justamente o contrário
             * do que a tela existe pra mostrar.
             *
             * draftAnoDasPicks já é a fonte da troca de picks e do mock: ela
             * cai no ano seguinte disponível quando o exato não tem picks.
             */
            $draftYear = draftAnoDasPicks($pdo, (int)$lotterySession['season_id']);
            $pickOwner = [];
            if ($draftYear > 0) {
                // O filtro por liga entra junto: com o ano sozinho, picks de
                // outras ligas do mesmo ano caíam no mesmo balde.
                /* O SWAP VEM JUNTO, e o par com ele.
                   Numa pick de swap ainda não se sabe quem escolhe: o lado SB
                   fica com a vaga melhor das duas e o SW com a pior, e isso só
                   se decide quando as duas saírem da urna. Mostrar o dono
                   registrado ali seria afirmar um resultado que o sorteio
                   ainda não deu. */
                /* NO SWAP, QUEM APARECE É O LADO SB.
                   O SB fica com a MELHOR das duas vagas, então é ele que leva a
                   bolinha se ela sair bem — e é o nome que faz sentido ver na
                   urna. O SW só se define no fim, com a vaga que sobrar.

                   `sb_*` sai do par: numa pick SW, o dono do SB está na pick
                   emparelhada; numa pick SB, é o dono dela mesma. */
                $stmtPk = $pdo->prepare('SELECT p.original_team_id, p.team_id AS owner_id,
                                                CONCAT(t.city," ",t.name) AS owner_name,
                                                t.photo_url AS owner_photo, t.conference AS owner_conf,
                                                p.swap_type,
                                                CONCAT(par_orig.city," ",par_orig.name) AS swap_com,
                                                par.original_team_id AS swap_com_id,
                                                CASE WHEN p.swap_type = "SB" THEN p.team_id ELSE par.team_id END AS sb_id,
                                                CASE WHEN p.swap_type = "SB" THEN CONCAT(t.city," ",t.name)
                                                     ELSE CONCAT(par_dono.city," ",par_dono.name) END AS sb_nome,
                                                CASE WHEN p.swap_type = "SB" THEN t.photo_url
                                                     ELSE par_dono.photo_url END AS sb_photo
                                         FROM picks p
                                         JOIN teams t ON t.id = p.team_id
                                         JOIN teams orig ON orig.id = p.original_team_id
                                    LEFT JOIN picks par ON par.id = p.swap_pair_pick_id
                                    LEFT JOIN teams par_orig ON par_orig.id = par.original_team_id
                                    LEFT JOIN teams par_dono ON par_dono.id = par.team_id
                                         WHERE CAST(p.season_year AS UNSIGNED) = ?
                                           AND orig.league = ?
                                           AND p.round = 1');
                $stmtPk->execute([$draftYear, $lotterySession['league']]);
                foreach ($stmtPk->fetchAll(PDO::FETCH_ASSOC) as $pk) {
                    $pickOwner[(int)$pk['original_team_id']] = $pk;
                }
            }
            // sigla de 3 letras a partir da cidade (ex.: Oakland -> OAK)
            $abbr3 = function ($full) {
                $city = trim((string)$full);
                $clean = preg_replace('/[^A-Za-zÀ-ÿ]/u', '', $city);
                $clean = iconv('UTF-8', 'ASCII//TRANSLIT', $clean) ?: $clean;
                return mb_strtoupper(mb_substr($clean, 0, 3));
            };
            $stmtCity = $pdo->prepare('SELECT city FROM teams WHERE id = ?');

            $orderOut = [];
            foreach ($finalOrderIds as $i => $tid) {
                $tid = (int)$tid;
                $actual = $i + 1;
                $expected = $expectedSlot[$tid] ?? $actual;
                $isPlayoff = in_array($tid, $playoffTeamIds, true);
                // Quem escolhe: dono atual da pick (pode ser outro time por troca/swap)
                $own = $pickOwner[$tid] ?? null;
                $isSwap = $own && (int)$own['owner_id'] !== $tid;
                $pickerId    = $isSwap ? (int)$own['owner_id'] : $tid;
                $pickerName  = $isSwap ? $own['owner_name'] : ($teamNames[$tid] ?? "Time #$tid");
                $pickerPhoto = $isSwap
                    ? ((!empty($own['owner_photo']) && trim($own['owner_photo']) !== '') ? $own['owner_photo'] : '/img/default-team.png')
                    : ($teamPhoto[$tid] ?? '/img/default-team.png');
                $pickerConf  = $isSwap ? ($own['owner_conf'] ?? '') : ($teamConf[$tid] ?? '');
                $originAbbr = '';
                if ($isSwap) {
                    $stmtCity->execute([$tid]);
                    $originAbbr = $abbr3($stmtCity->fetchColumn() ?: ($teamNames[$tid] ?? ''));
                }

                $orderOut[] = [
                    'position' => $actual,
                    'team_id' => $pickerId,
                    'team_name' => $pickerName,
                    'conference' => $pickerConf,
                    'photo_url' => $pickerPhoto,
                    'source' => $isPlayoff ? 'playoff' : 'lottery',
                    'group' => $isPlayoff ? 0 : ($groupOf[$tid] ?? 0),
                    'expected_slot' => $expected,
                    'delta' => $isPlayoff ? 0 : ($expected - $actual), // >0 subiu, <0 caiu
                    // swap: o slot veio da campanha do time de origem
                    // `is_swap` aqui significa "a pick mudou de dono", que não é
                    // a mesma coisa que o SWAP de posição do edital — este vem
                    // em `swap_tipo`, e é o que ainda não tem resultado.
                    'is_swap' => (bool)$isSwap,
                    'swap_tipo' => $own['swap_type'] ?? null,
                    'swap_com'  => $own['swap_com'] ?? null,
                    // Quem e a vaga do outro lado, por id: e assim que a tela acha o par.
                    'swap_com_id' => isset($own['swap_com_id']) ? (int)$own['swap_com_id'] : null,
                    'sb_id'     => isset($own['sb_id']) ? (int)$own['sb_id'] : null,
                    // O lado SB vai junto: e o nome que a urna e o bot mostram.
                    'sb_nome'   => $own['sb_nome'] ?? null,
                    'origin_team_id' => $tid,
                    'origin_name' => $teamNames[$tid] ?? '',
                    'origin_abbr' => $originAbbr,
                ];
            }

            // Quem passou na frente de cada time que caiu: times naturalmente ATRÁS
            // (expected_slot maior) que terminaram numa pick melhor (position menor).
            // A quantidade bate exatamente com o tamanho da queda.
            foreach ($orderOut as &$e) {
                $e['passed_by'] = [];
                if ($e['source'] === 'playoff' || $e['delta'] >= 0) continue;
                foreach ($orderOut as $o) {
                    if ($o['position'] === $e['position']) continue;
                    if ($o['position'] < $e['position'] && $o['expected_slot'] > $e['expected_slot']) {
                        $e['passed_by'][] = [
                            'team_id' => $o['team_id'],
                            'team_name' => $o['team_name'],
                            'photo_url' => $o['photo_url'],
                        ];
                    }
                }
            }
            unset($e);
            $ballsOut = [];
            foreach ($eligible as $row) {
                $tid = (int)$row['team_id'];
                $g = $groupOf[$tid] ?? 2;
                $meta = $GROUP_META[$g];
                $b = $balls[$tid] ?? 0;
                $ballsOut[] = [
                    'team_id' => $tid,
                    'team_name' => $teamNames[$tid] ?? "Time #$tid",
                    'conference' => $teamConf[$tid] ?? '',
                    'photo_url' => $teamPhoto[$tid] ?? '/img/default-team.png',
                    'position_anterior' => (int)$row['position'],
                    'group' => $g,
                    'group_label' => $meta['label'],
                    'balls' => $b,
                    /* QUEM VAI ESCOLHER COM ESTA BOLA.
                       A urna é montada pela CAMPANHA — é dela que saem as
                       bolinhas —, mas a pick pode ter sido trocada, e aí quem
                       escolhe é outro. O quadro mostrava o dono da campanha
                       como se fosse escolher, e o GM que comprou a pick não se
                       via em lugar nenhum.

                       `$pickOwner` já foi montado acima pra ordem final, com a
                       classe de picks desta sessão e filtrado pela liga. Nulo
                       quando a pick continua com o dono original — a tela não
                       precisa dizer "via ele mesmo". */
                    'escolhe_id'    => isset($pickOwner[$tid]) ? (int)$pickOwner[$tid]['owner_id'] : $tid,
                    'escolhe_nome'  => $pickOwner[$tid]['owner_name'] ?? ($teamNames[$tid] ?? "Time #$tid"),
                    'escolhe_photo' => $pickOwner[$tid]['owner_photo'] ?? ($teamPhoto[$tid] ?? null),
                    'via_nome'      => (isset($pickOwner[$tid]) && (int)$pickOwner[$tid]['owner_id'] !== $tid)
                                       ? ($teamNames[$tid] ?? '') : null,
                    /* Pick em swap: o lado SB fica com a melhor das duas vagas,
                       então é ele que a tela mostra — com o selo dizendo que é
                       swap, pra ninguém ler como dono definido. */
                    'swap_tipo'     => $pickOwner[$tid]['swap_type'] ?? null,
                    'swap_com'      => $pickOwner[$tid]['swap_com'] ?? null,
                    'swap_com_id'   => isset($pickOwner[$tid]['swap_com_id']) ? (int)$pickOwner[$tid]['swap_com_id'] : null,
                    'sb_id'         => isset($pickOwner[$tid]['sb_id']) ? (int)$pickOwner[$tid]['sb_id'] : null,
                    // De quem é a CAMPANHA desta bolinha. No swap o card mostra
                    // o dono do SB, então sem isto não dá pra dizer de qual das
                    // duas vagas do par a bolinha saiu.
                    'origin_name'   => $teamNames[$tid] ?? '',
                    'sb_nome'       => $pickOwner[$tid]['sb_nome'] ?? null,
                    'sb_photo'      => $pickOwner[$tid]['sb_photo'] ?? null,
                    // A chance da pick nº 1 é a única faixa que soma 100% entre
                    // os times — é a que o comunicado da liga anuncia.
                    'top1_pct' => $odds['top1'][$tid] ?? 0,
                    'top3_pct' => $odds['top3'][$tid] ?? 0,
                    'top5_pct' => $odds['top5'][$tid] ?? 0,
                    'odds_pct' => $totalBalls > 0 ? round(($b / $totalBalls) * 100, 2) : 0,
                    // Marcado pelo admin (fato de jogo) ou deduzido da ordem.
                    'group_declarado' => isset($declarados[$tid]),
                ];
            }
            // Ordena por grupo e, dentro do grupo, da pior pra melhor campanha.
            usort($ballsOut, function ($a, $b) use ($badness) {
                if ($a['group'] !== $b['group']) return $a['group'] <=> $b['group'];
                return $badness($a['team_id'], $b['team_id']);
            });

            echo json_encode([
                'success' => true,
                'draft_session_id' => (int)$draftSessionId,
                'standings_season_id' => (int)$standingsSeasonId,
                'standings_season_number' => $standingsSeasonNumber,
                'eligible_count' => $eligibleCount,
                'playoff_count' => count($playoffTail),
                'balls' => $ballsOut,
                'total_balls' => $totalBalls,
                /* A chance de cada time em CADA pick. É o que fecha 100% nos
                   dois sentidos — por time e por escolha —, e é simulada
                   porque inclui o piso de proteção, que remaneja a ordem
                   depois do sorteio. Cacheada por urna. */
                'matriz' => loteriaMatriz($balls, $group1, $FLOOR_CAP),
                'order' => $orderOut,
                'adjustments' => $adjustments,
                'group_meta' => $GROUP_META,
                // A tela precisa saber que este resultado NAO e um sorteio:
                // mostrar "ordem definida" numa previa faria a pessoa achar
                // que ja aconteceu.
                'preview' => $apenasPreview,
                /* Liga que ainda não jogou: a tela mostra a tabela do 3-2-1
                   e os quatro grupos, que aqui não valem — todo mundo tem a
                   mesma chance. Sem este aviso a pessoa lê "24% / 39%" numa
                   loteria em que ninguém tem 24% de nada. */
                'sem_campanha' => $semCampanha,
            ]);
            break;

        /* ADMIN: grava a ordem de campanha dos times de loteria.
           É a mesma lista que o card Pontuação preenche (17º em diante) —
           aqui ela é editada de dentro da cerimônia, onde o erro aparece:
           o admin vê o time no grupo errado no quadro e corrige ali.
           Grava só os elegíveis; quem foi pro playoff não é reordenado. */
        /* ── A CERIMÔNIA AO VIVO ────────────────────────────────────────
           O sorteio não escrevia nada: a ordem saía do servidor e vivia no
           navegador de quem apertou o botão. Funciona pra quem conduz e não
           existe pra mais ninguém — a liga inteira ficava olhando uma tela
           parada enquanto o admin revelava.

           Aqui a ordem passa a existir fora daquele navegador, junto do que
           já foi revelado. Não é o draft: aplicar a ordem continua sendo o
           "Confirmar", que é outra ação. Isto é só o retrato do que está
           acontecendo, pra quem está assistindo poder ver. */
        case 'lottery_transmitir': {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }
            $sid   = (int)($data['draft_session_id'] ?? 0);
            $ordem = $data['ordem'] ?? null;
            if (!$sid || !is_array($ordem) || !$ordem) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }
            $stLiga = $pdo->prepare('SELECT league FROM draft_sessions WHERE id = ?');
            $stLiga->execute([$sid]);
            $ligaSessao = $stLiga->fetchColumn();
            if (!$ligaSessao) {
                echo json_encode(['success' => false, 'error' => 'Sessão não encontrada']);
                exit;
            }
            $ehAdminGeral = ($user['user_type'] ?? '') === 'admin';
            if (!$ehAdminGeral && !in_array($ligaSessao, getAdminLeagues($pdo, (int)$user['id']), true)) {
                echo json_encode(['success' => false, 'error' => 'Você não administra esta liga']);
                exit;
            }

            garantirTabelaTransmissao($pdo);

            /* ── ZERAR AS REVELADAS SÓ QUANDO A ORDEM MUDA DE VERDADE ─────
               Isto zerava `reveladas` em toda chamada, e qualquer tela de
               admin que abrisse no meio da cerimônia chamava aqui: a liga
               estava na pick 15 e o servidor passava a dizer que nada tinha
               saído. A ordem continuava certa — por isso o estrago aparecia
               como tela embaralhada, não como pick errada —, mas as telas
               perdiam o fio de onde a cerimônia estava.

               Republicar a MESMA ordem não é outra cerimônia, é a mesma. Só
               quando alguma vaga troca de dono é que a contagem recomeça. */
            $stAtual = $pdo->prepare('SELECT ordem, reveladas FROM lottery_broadcast WHERE draft_session_id = ?');
            $stAtual->execute([$sid]);
            $atual = $stAtual->fetch(PDO::FETCH_ASSOC);

            $donos = static function ($lista): array {
                $m = [];
                foreach ((array)$lista as $o) {
                    $p = (int)($o['position'] ?? 0);
                    if ($p) $m[$p] = (int)($o['team_id'] ?? 0);
                }
                ksort($m);
                return $m;
            };
            $mesmaOrdem = $atual
                && $donos(json_decode((string)$atual['ordem'], true) ?: []) === $donos($ordem);

            if ($mesmaOrdem) {
                $pdo->prepare('UPDATE lottery_broadcast SET ajustes = ?, atualizado_em = NOW()
                                WHERE draft_session_id = ?')
                    ->execute([json_encode($data['ajustes'] ?? [], JSON_UNESCAPED_UNICODE), $sid]);
            } else {
                $pdo->prepare(
                    'INSERT INTO lottery_broadcast (draft_session_id, league, ordem, ajustes, reveladas, atualizado_em)
                     VALUES (?, ?, ?, ?, "", NOW())
                     ON DUPLICATE KEY UPDATE ordem = VALUES(ordem), ajustes = VALUES(ajustes),
                                             reveladas = "", atualizado_em = NOW()'
                )->execute([
                    $sid, $ligaSessao,
                    json_encode($ordem, JSON_UNESCAPED_UNICODE),
                    json_encode($data['ajustes'] ?? [], JSON_UNESCAPED_UNICODE),
                ]);
            }
            // Anota qual ordem da tabela esta cerimônia usou. @see loteriaSeguirTabela
            loteriaRegistrarAplicada($pdo, (int)$sid);
            echo json_encode(['success' => true, 'mesma_ordem' => $mesmaOrdem,
                              'reveladas_mantidas' => $mesmaOrdem ? (string)$atual['reveladas'] : '']);
            break;
        }

        case 'lottery_revelar': {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }
            $sid = (int)($data['draft_session_id'] ?? 0);
            $pos = (int)($data['position'] ?? 0);
            if (!$sid || $pos < 1) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }
            garantirTabelaTransmissao($pdo);
            $st = $pdo->prepare('SELECT reveladas FROM lottery_broadcast WHERE draft_session_id = ?');
            $st->execute([$sid]);
            $atual = $st->fetchColumn();
            if ($atual === false) {
                echo json_encode(['success' => false, 'error' => 'Não há cerimônia no ar para esta sessão']);
                exit;
            }
            $lista = array_filter(array_map('intval', explode(',', (string)$atual)));

            /* Só avisa o grupo quando a escolha é revelada PELA PRIMEIRA VEZ.
               A tela chama o revelar de novo em alguns caminhos (recarregar a
               cerimônia, reenviar), e sem isso a mesma pick seria anunciada
               duas ou três vezes no WhatsApp. */
            $inedita  = !in_array($pos, $lista, true);
            if ($inedita) $lista[] = $pos;
            $novidade = $inedita;

            /* O painel de ajuste republica: sortear de novo zera as reveladas,
               e as escolhas que já estavam no ar voltam parecendo inéditas.
               Sem isto, registrar a 13ª reanunciaria 14, 15 e 16 no grupo.
               Quem chama diz quais dessas já são conhecidas da liga. */
            if (!empty($data['silencioso'])) $novidade = false;

            $pdo->prepare('UPDATE lottery_broadcast SET reveladas = ?, atualizado_em = NOW() WHERE draft_session_id = ?')
                ->execute([implode(',', $lista), $sid]);

            /* A ESCOLHA REVELADA VIRA VAGA NO DRAFT NA HORA.
               Antes ela vivia só em `lottery_broadcast.reveladas`, que é
               exibição — a ordem de verdade só nascia no "Confirmar e aplicar",
               lá no fim. Enquanto isso, qualquer re-sorteio zerava as reveladas
               e o que já tinha saído sumia: era preciso relançar tudo no painel
               de ajuste, e sumia de novo.

               Grava só o que JÁ FOI REVELADO. As posições que ainda estão na
               urna continuam fora do banco — publicá-las adiantaria o resultado
               pra quem consultasse a API no meio da cerimônia.

               Grava mesmo quando o anúncio é silenciado: calar o grupo é
               sobre não repetir a notícia, não sobre deixar a pick de fora
               do draft. */
            {
                try {
                    $tr = $pdo->prepare('SELECT ordem FROM lottery_broadcast WHERE draft_session_id = ?');
                    $tr->execute([$sid]);
                    $ordemAr = json_decode((string)$tr->fetchColumn(), true);
                    /* Cada item carrega a própria `position`, e ela é a
                       verdade — o índice no array é só onde ele calhou de
                       estar. Já vi os dois divergirem, e aí gravar pelo
                       índice põe o time errado na vaga. */
                    $item = null;
                    if (is_array($ordemAr)) {
                        foreach ($ordemAr as $cand) {
                            if (is_array($cand) && (int)($cand['position'] ?? 0) === $pos) { $item = $cand; break; }
                        }
                        if ($item === null) $item = $ordemAr[$pos - 1] ?? null;
                    }

                    // `team_id` é quem escolhe; `origin_team_id` é de quem é a
                    // vaga — a distinção que a pick usa pra se ligar a ela.
                    $quemEscolhe = is_array($item) ? (int)($item['team_id'] ?? 0) : (int)$item;
                    $daVaga = is_array($item) ? (int)($item['origin_team_id'] ?? $quemEscolhe) : $quemEscolhe;

                    if ($quemEscolhe > 0) {
                        $ex = $pdo->prepare('SELECT id FROM draft_order
                                              WHERE draft_session_id = ? AND round = 1 AND pick_position = ?');
                        $ex->execute([$sid, $pos]);
                        $vagaId = (int)($ex->fetchColumn() ?: 0);

                        if ($vagaId > 0) {
                            $pdo->prepare('UPDATE draft_order SET team_id = ?, original_team_id = ? WHERE id = ?')
                                ->execute([$quemEscolhe, $daVaga ?: $quemEscolhe, $vagaId]);
                        } else {
                            $pdo->prepare('INSERT INTO draft_order
                                (draft_session_id, round, pick_position, team_id, original_team_id)
                                VALUES (?, 1, ?, ?, ?)')
                                ->execute([$sid, $pos, $quemEscolhe, $daVaga ?: $quemEscolhe]);
                        }
                    }
                } catch (Throwable $e) {
                    // Persistir é o objetivo, mas não pode derrubar a cerimônia:
                    // a revelação já está gravada em `reveladas` acima.
                    error_log('[lottery_revelar] gravar vaga: ' . $e->getMessage());
                }
            }

            if ($novidade) {
                require_once __DIR__ . '/../backend/loteria_bot.php';
                /* SÓ O GRUPO. Vale igual pra cerimônia ao vivo e pro ajuste
                   manual: os dois caminham por aqui, e pra quem lê no grupo é
                   o mesmo fato.

                   O push e o WhatsApp no particular saíram em 23/11/2026, por
                   decisão da administração: a loteria é um evento de grupo, e
                   quem acompanha está no grupo. Uma cerimônia de 14 picks virava
                   14 notificações no celular de cada GM, e 'loteria' nem estava
                   no getNotifCatalog — ninguém conseguia desligar. */
                loteriaBotAnunciarEscolha($pdo, $sid, $pos);
            }

            echo json_encode(['success' => true, 'reveladas' => array_values($lista)]);
            break;
        }

        case 'save_lottery_order':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }
            $seasonIdOrdem = (int)($data['season_id'] ?? 0);
            $ordemTimes    = is_array($data['ordem'] ?? null) ? $data['ordem'] : [];
            $ordemCauda    = is_array($data['ordem_playoff'] ?? null) ? $data['ordem_playoff'] : [];
            $gruposMarcados = is_array($data['grupos'] ?? null) ? $data['grupos'] : [];
            if (!$seasonIdOrdem || (count($ordemTimes) < 2 && count($ordemCauda) < 2 && !$gruposMarcados)) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }

            $stmtLiga = $pdo->prepare('SELECT league FROM seasons WHERE id = ?');
            $stmtLiga->execute([$seasonIdOrdem]);
            $ligaOrdem = $stmtLiga->fetchColumn();
            if (!$ligaOrdem) {
                echo json_encode(['success' => false, 'error' => 'Temporada não encontrada']);
                exit;
            }
            if (!in_array($ligaOrdem, getAdminLeagues($pdo, (int)$user['id']), true)) {
                echo json_encode(['success' => false, 'error' => 'Você não administra a ' . $ligaOrdem]);
                exit;
            }

            // Só entram times que estão mesmo na classificação desta temporada.
            $stmtVal = $pdo->prepare('SELECT team_id FROM season_standings WHERE season_id = ?');
            $stmtVal->execute([$seasonIdOrdem]);
            $idsValidos = array_flip(array_map('intval', $stmtVal->fetchAll(PDO::FETCH_COLUMN)));
            $limpar = function (array $lista) use ($idsValidos) {
                $saida = [];
                foreach ($lista as $tidOrdem) {
                    $tidOrdem = (int)$tidOrdem;
                    if (isset($idsValidos[$tidOrdem]) && !in_array($tidOrdem, $saida, true)) {
                        $saida[] = $tidOrdem;
                    }
                }
                return $saida;
            };
            $ordemLimpa = $limpar($ordemTimes);
            $caudaLimpa = $limpar($ordemCauda);
            if (count($ordemLimpa) !== count($ordemTimes) || count($caudaLimpa) !== count($ordemCauda)) {
                echo json_encode(['success' => false, 'error' => 'A ordem tem times repetidos ou que não estão na classificação desta temporada.']);
                exit;
            }
            // Um time não pode estar nos dois lados: ou entrou na loteria, ou foi pro playoff.
            if (array_intersect($ordemLimpa, $caudaLimpa)) {
                echo json_encode(['success' => false, 'error' => 'Um mesmo time apareceu na loteria e no playoff.']);
                exit;
            }

            /* As colunas nasceram depois da tabela, e CREATE TABLE IF NOT
               EXISTS não mexe em tabela existente — bancos antigos chegam
               aqui sem elas. O erro de "já existe" é o caso normal. */
            try { $pdo->exec('ALTER TABLE season_standings ADD COLUMN overall_position INT NULL'); } catch (Throwable $e) { /* já existe */ }
            try { $pdo->exec('ALTER TABLE season_standings ADD COLUMN draft_tail_position INT NULL'); } catch (Throwable $e) { /* já existe */ }

            /* Duas listas, dois significados — e é por isso que não moram na
               mesma coluna.

               `overall_position` é CAMPANHA: convenção do card Pontuação, os
               16 classificados de 1 a 16 e quem ficou de fora de 17 em
               diante. A lista chega do pior pro melhor, então o primeiro
               leva o número mais alto.

               `draft_tail_position` é ORDEM DE ESCOLHA entre os
               classificados, que não é campanha nenhuma: sai de quão longe o
               time foi nos playoffs, e o campeão pica por último mesmo tendo
               sido o melhor. Gravar isso como colocação geral faria o
               campeão virar o 1º da liga na loteria do ano seguinte. */
            $topoSalvar = 16 + count($ordemLimpa);

            /* COM A ORDEM GERAL COMPLETA (card Pontuação, do 1º ao último), os
               números dos que ficaram fora não são mais 17 em diante: um 9º do
               Leste pode ser o 15º geral. Renumerar a partir do 16 colidiria
               com o número de um classificado. Então a nova ordem REUSA os
               números que esses times já tinham — o pior da lista fica com o
               maior deles — e os classificados não mudam. */
            $numerosExistentes = null;
            if ($ordemLimpa) {
                $phOrdem = implode(',', array_fill(0, count($ordemLimpa), '?'));
                $stNums = $pdo->prepare("SELECT overall_position FROM season_standings
                                          WHERE season_id = ? AND team_id IN ($phOrdem) AND overall_position IS NOT NULL");
                $stNums->execute(array_merge([$seasonIdOrdem], $ordemLimpa));
                $nums = array_map('intval', $stNums->fetchAll(PDO::FETCH_COLUMN));
                if (count($nums) === count($ordemLimpa) && count(array_unique($nums)) === count($nums)) {
                    rsort($nums);
                    $numerosExistentes = $nums;
                }
            }
            try {
                $pdo->beginTransaction();
                $stmtUpd = $pdo->prepare('UPDATE season_standings SET overall_position = ? WHERE season_id = ? AND team_id = ?');
                foreach ($ordemLimpa as $iSalvar => $tidOrdem) {
                    $numero = $numerosExistentes !== null ? $numerosExistentes[$iSalvar] : $topoSalvar - $iSalvar;
                    $stmtUpd->execute([$numero, $seasonIdOrdem, $tidOrdem]);
                }
                $stmtCauda = $pdo->prepare('UPDATE season_standings SET draft_tail_position = ? WHERE season_id = ? AND team_id = ?');
                foreach ($caudaLimpa as $iSalvar => $tidOrdem) {
                    $stmtCauda->execute([$iSalvar + 1, $seasonIdOrdem, $tidOrdem]);
                }

                /* O GRUPO DECLARADO. Vem sempre completo — inclusive os times
                   que voltaram pro automático, como NULL —, porque a lista
                   parcial não tem como dizer "este aqui eu desmarquei". */
                if ($gruposMarcados) {
                    $stmtGrupo = $pdo->prepare('UPDATE season_standings SET lottery_group = ? WHERE season_id = ? AND team_id = ?');
                    foreach ($gruposMarcados as $tidGrupo => $gGrupo) {
                        $tidGrupo = (int)$tidGrupo;
                        if (!isset($idsValidos[$tidGrupo])) continue;
                        $gGrupo = (int)$gGrupo;
                        $stmtGrupo->execute([($gGrupo >= 1 && $gGrupo <= 4) ? $gGrupo : null, $seasonIdOrdem, $tidGrupo]);
                    }
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                echo json_encode(['success' => false, 'error' => 'Não foi possível gravar a ordem.']);
                exit;
            }

            echo json_encode(['success' => true, 'total' => count($ordemLimpa) + count($caudaLimpa)]);
            break;

        // ADMIN: Definir ordem completa (sem "via", permite repetição, sem snake)
        case 'set_draft_order':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $draftSessionId = $data['draft_session_id'] ?? null;
            $teamOrder = $data['team_order'] ?? [];
            if (!$draftSessionId || empty($teamOrder) || !is_array($teamOrder)) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }

            /*
             * UM TIME, UMA VAGA POR RODADA.
             *
             * A vaga pertence ao time de ORIGEM, e é por (origem, rodada, ano)
             * que a pick se liga a ela. Com o mesmo time repetido na ordem, N
             * vagas apontam pra uma pick só e a ligação deixa de existir: quem
             * escolhe para de bater com o dono, e o número da escolha some da
             * Trade Machine. Não dá erro em lugar nenhum — a ordem fica
             * gravada e o estrago só aparece nas telas.
             *
             * Encontrado na auditoria: uma sessão com o mesmo time como origem
             * de seis vagas da 1ª rodada, e 52 vagas divergentes por causa
             * disso. save_lottery_order já recusava repetido; aqui não.
             */
            $ordemInteira = array_map('intval', array_values($teamOrder));
            $repetidos = array_values(array_unique(array_diff_assoc($ordemInteira, array_unique($ordemInteira))));
            if ($repetidos) {
                $nomes = draftNomesDosTimes($pdo, $repetidos);
                echo json_encode(['success' => false, 'error' =>
                    'A ordem tem time repetido: ' . implode(', ', array_map(
                        fn($id) => $nomes[$id] ?? ('Time ' . $id), $repetidos))
                    . '. Cada time ocupa uma vaga por rodada — repetir quebra a ligação entre a pick e a vaga.']);
                exit;
            }

            $stmtSession = $pdo->prepare('SELECT * FROM draft_sessions WHERE id = ? AND status = "setup"');
            $stmtSession->execute([$draftSessionId]);
            $session = $stmtSession->fetch();
            if (!$session) {
                echo json_encode(['success' => false, 'error' => 'Sessão não encontrada ou já iniciada']);
                exit;
            }
            // O GM só aplica ordem na(s) liga(s) que administra.
            $myLeagues = array_values(array_intersect(['ELITE', 'NEXT', 'RISE', 'ROOKIE'], getAdminLeagues($pdo, (int)$user['id'])));
            if (!in_array($session['league'], $myLeagues, true)) {
                echo json_encode(['success' => false, 'error' => 'Você não administra a liga desta sessão de draft']);
                exit;
            }

            try {
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM draft_order WHERE draft_session_id = ?')->execute([(int)$draftSessionId]);

                for ($round = 1; $round <= (int)$session['total_rounds']; $round++) {
                    foreach (array_values($teamOrder) as $position => $teamIdInOrder) {
                        $pdo->prepare(
                            'INSERT INTO draft_order (draft_session_id, team_id, original_team_id, pick_position, round, traded_from_team_id)
                             VALUES (?, ?, ?, ?, ?, ?)'
                        )->execute([
                            (int)$draftSessionId,
                            (int)$teamIdInOrder,
                            (int)$teamIdInOrder,
                            (int)($position + 1),
                            (int)$round,
                            null
                        ]);
                    }
                }

                $pdo->commit();
                recalculateOrderPositions($pdo, (int)$draftSessionId);

                // As picks protegidas se resolvem AQUI, antes de dizer quem
                // escolhe: agora as posições existem, então dá pra saber se
                // cada protegida caiu na faixa. Quem não passou muda de dono
                // nesta hora, e é esse dono novo que a sincronização abaixo
                // tem que enxergar — na ordem inversa, a ordem sairia com o
                // dono errado até alguém reaplicar.
                $protecoes = protecaoResolverNoDraft($pdo, (int)$draftSessionId);

                // A ordem acabou de ser gravada com team_id = time de origem,
                // ou seja, ignorando quem comprou pick numa troca. Aqui ela
                // passa a dizer quem escolhe de verdade — dono atual da pick,
                // e depois o swap trocando as vagas entre os dois donos.
                $sinc = draftSincronizarOrdem($pdo, (int)$draftSessionId);

                // O resumo do que a loteria decidiu além da ordem: as picks
                // protegidas que passaram ou não, e onde cada swap parou.
                // Vai com NOME de time, não id: quem lê é uma pessoa, e é a
                // única hora em que o desfecho faz sentido — depois, a ordem
                // só mostra o resultado, sem dizer que houve um acordo.
                $ids = [];
                foreach ($protecoes as $p) { $ids[] = $p['de']; $ids[] = $p['para']; }
                foreach ($sinc['pares'] ?? [] as $p) {
                    $ids[] = $p['time_melhor']; $ids[] = $p['time_pior'];
                    $ids[] = $p['vaga_melhor_de']; $ids[] = $p['vaga_pior_de'];
                }
                $nomes = draftNomesDosTimes($pdo, $ids);
                $nome = fn($id) => $nomes[(int)$id] ?? ('Time ' . (int)$id);

                $eventos = [];
                foreach ($protecoes as $p) {
                    $passou = $p['resultado'] === 'passou';
                    $eventos[] = [
                        'tipo' => 'protecao',
                        'passou' => $passou,
                        'texto' => sprintf(
                            $passou
                                ? 'Pick %d do %s caiu em %dº — fora da proteção %s, vai pro %s.'
                                : 'Pick %d do %s caiu em %dº — dentro da proteção %s, NÃO passa: fica com o %s.',
                            $p['ano'], $nome($p['de']), $p['posicao'],
                            protecaoRotulo($p['protecao']),
                            $passou ? $nome($p['para']) : $nome($p['de'])),
                        'extra' => (!$passou && $p['lastro'])
                            ? sprintf('O %s leva a pick de %d do %s no lugar.',
                                      $nome($p['para']), $p['ano'] + 1, $nome($p['de']))
                            : ((!$passou && !$p['lastro'])
                                ? 'ATENÇÃO: o time não tem a pick do ano seguinte — a dívida ficou sem pagamento.'
                                : ''),
                    ];
                }
                foreach ($sinc['pares'] ?? [] as $p) {
                    $eventos[] = [
                        'tipo' => 'swap',
                        'passou' => true,
                        'texto' => sprintf('Swap entre %s (%dº) e %s (%dº): o %s escolhe em %dº e o %s em %dº.',
                            $nome($p['vaga_melhor_de']), $p['pos_melhor'],
                            $nome($p['vaga_pior_de']), $p['pos_pior'],
                            $nome($p['time_melhor']), $p['pos_melhor'],
                            $nome($p['time_pior']), $p['pos_pior']),
                        'extra' => '',
                    ];
                }

                echo json_encode(['success' => true, 'message' => 'Ordem definida com sucesso',
                                  'ajustes' => $sinc, 'protecoes' => $protecoes,
                                  'eventos' => $eventos]);
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('[draft/apply_order] ' . $e->getMessage());
                echo json_encode(['success' => false, 'error' => 'Erro ao definir ordem']);
            }
            break;

        // JOGADOR/ADMIN: Trocar pick em andamento
        case 'trade_pick':
            $draftSessionId = $data['draft_session_id'] ?? null;
            $pickId = $data['pick_id'] ?? null;
            $toTeamId = $data['to_team_id'] ?? null;

            if (!$draftSessionId || !$pickId || !$toTeamId) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }

            $stmtSession = $pdo->prepare('SELECT * FROM draft_sessions WHERE id = ?');
            $stmtSession->execute([(int)$draftSessionId]);
            $session = $stmtSession->fetch(PDO::FETCH_ASSOC);
            if (!$session) {
                echo json_encode(['success' => false, 'error' => 'Sessão não encontrada']);
                exit;
            }

            if (($session['status'] ?? '') !== 'in_progress') {
                echo json_encode(['success' => false, 'error' => 'Só é possível trocar pick com draft em andamento']);
                exit;
            }

            $stmtPick = $pdo->prepare('SELECT * FROM draft_order WHERE id = ? AND draft_session_id = ?');
            $stmtPick->execute([(int)$pickId, (int)$draftSessionId]);
            $pick = $stmtPick->fetch(PDO::FETCH_ASSOC);
            if (!$pick) {
                echo json_encode(['success' => false, 'error' => 'Pick não encontrada']);
                exit;
            }

            if (!empty($pick['picked_player_id'])) {
                echo json_encode(['success' => false, 'error' => 'Essa pick já foi utilizada']);
                exit;
            }

            /* VAGA SOB SWAP NÃO SE TROCA AQUI. O dono dela é recalculado a
               cada leitura da ordem, então a troca manual era desfeita no
               primeiro F5 — depois de a tela ter dito que deu certo. Melhor
               recusar dizendo por quê: o conserto é desfazer o swap na pick,
               não renomear o dono da vaga. @see draftSwapDaVaga */
            require_once __DIR__ . '/../backend/draft_swaps.php';
            $swapDaVaga = draftSwapDaVaga($pdo, (int)$draftSessionId, $pick);
            if ($swapDaVaga) {
                $nomes = draftNomesDosTimes($pdo, [$swapDaVaga['dono_melhor'], $swapDaVaga['dono_pior']]);
                echo json_encode(['success' => false, 'error' =>
                    'Essa vaga é decidida por um swap entre as escolhas '
                    . $swapDaVaga['pos_melhor'] . ' e ' . $swapDaVaga['pos_pior'] . ': '
                    . ($nomes[$swapDaVaga['dono_melhor']] ?? 'quem tem o SB') . ' fica com a '
                    . $swapDaVaga['pos_melhor'] . ' e '
                    . ($nomes[$swapDaVaga['dono_pior']] ?? 'quem tem o SW') . ' com a '
                    . $swapDaVaga['pos_pior'] . '. '
                    . 'Trocar o dono aqui seria desfeito sozinho — mexa no swap da pick.']);
                exit;
            }

            $fromTeamId = (int)$pick['team_id'];
            $toTeamId = (int)$toTeamId;
            if ($fromTeamId === $toTeamId) {
                echo json_encode(['success' => false, 'error' => 'A pick já pertence a esse time']);
                exit;
            }

            if (!$isAdmin) {
                if (!$team || (int)$team['id'] !== $fromTeamId) {
                    http_response_code(403);
                    echo json_encode(['success' => false, 'error' => 'Você só pode trocar picks do seu time']);
                    exit;
                }
            }

            $stmtToTeam = $pdo->prepare('SELECT id, league FROM teams WHERE id = ?');
            $stmtToTeam->execute([$toTeamId]);
            $toTeam = $stmtToTeam->fetch(PDO::FETCH_ASSOC);
            if (!$toTeam) {
                echo json_encode(['success' => false, 'error' => 'Time de destino não encontrado']);
                exit;
            }

            if (($toTeam['league'] ?? null) !== ($session['league'] ?? null)) {
                echo json_encode(['success' => false, 'error' => 'O time de destino precisa ser da mesma liga']);
                exit;
            }

            try {
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE draft_order SET team_id = ?, traded_from_team_id = ? WHERE id = ?')
                    ->execute([(int)$toTeamId, (int)$fromTeamId, (int)$pickId]);

                /*
                 * A VAGA NÃO É A FONTE DA VERDADE — A PICK É.
                 *
                 * Mudar só `draft_order` não durava: draftSincronizarOrdem()
                 * reescreve o dono de cada vaga a partir de `picks`, e ela
                 * roda toda vez que a ordem é carregada. Ou seja, a troca era
                 * desfeita no primeiro F5 — o admin transferia a pick 4 pro
                 * Indiana e ela voltava pro Golden State sozinha, sem erro
                 * nenhum na tela.
                 *
                 * A pick é achada por (original_team_id, round, ANO), a mesma
                 * chave que a sincronização usa. Nunca por season_id: ele
                 * guarda onde a pick foi GERADA, não qual draft a distribui.
                 */
                $anoDaPick = draftAnoDasPicks($pdo, (int)$session['season_id']);
                if ($anoDaPick > 0) {
                    $pdo->prepare('UPDATE picks
                                      SET team_id = ?, last_owner_team_id = ?
                                    WHERE original_team_id = ? AND round = ?
                                      AND CAST(season_year AS UNSIGNED) = ?')
                        ->execute([
                            (int)$toTeamId, (int)$fromTeamId,
                            (int)$pick['original_team_id'], (int)$pick['round'], $anoDaPick,
                        ]);
                }
                $isCurrentPick = ($session['status'] ?? '') === 'in_progress'
                    && (int)$pick['round'] === (int)$session['current_round']
                    && (int)$pick['pick_position'] === (int)$session['current_pick'];
                if ($isCurrentPick) {
                    $pdo->prepare('UPDATE draft_sessions SET current_pick_started_at = NOW() WHERE id = ?')
                        ->execute([(int)$draftSessionId]);
                }
                $pdo->commit();
                echo json_encode(['success' => true, 'message' => 'Pick trocada com sucesso!']);
                if ($isCurrentPick) {
                    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                    try { notifyNextPick($pdo, (int)$toTeamId, (int)$pick['round'], (int)$pick['pick_position']); } catch (Exception $e) {}
                }
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                echo json_encode(['success' => false, 'error' => 'Erro ao trocar pick']);
            }
            break;

        // ADMIN: Iniciar draft
        case 'start_draft':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $draftSessionId = $data['draft_session_id'] ?? null;
            $stmtSession = $pdo->prepare('SELECT * FROM draft_sessions WHERE id = ? AND status = "setup"');
            $stmtSession->execute([$draftSessionId]);
            $session = $stmtSession->fetch();
            if (!$session) {
                echo json_encode(['success' => false, 'error' => 'Sessão não encontrada ou já iniciada']);
                exit;
            }

            $stmtOrder = $pdo->prepare('SELECT COUNT(*) as total FROM draft_order WHERE draft_session_id = ?');
            $stmtOrder->execute([$draftSessionId]);
            $orderCount = (int)($stmtOrder->fetch()['total'] ?? 0);
            if ($orderCount === 0) {
                echo json_encode(['success' => false, 'error' => 'Defina a ordem do draft antes de iniciar']);
                exit;
            }

            /* NÃO COMEÇA COM TIME REPETIDO. Cada time é origem de uma vaga por
               rodada, e depois da primeira escolha o conserto é na mão: a hora
               de barrar é esta. */
            $stmtRep = $pdo->prepare('SELECT DISTINCT original_team_id FROM (
                                          SELECT original_team_id FROM draft_order WHERE draft_session_id = ?
                                        GROUP BY round, original_team_id HAVING COUNT(*) > 1) x');
            $stmtRep->execute([(int)$draftSessionId]);
            $repetidos = array_map('intval', $stmtRep->fetchAll(PDO::FETCH_COLUMN));
            if ($repetidos) {
                echo json_encode(['success' => false, 'error' => 'O draft não pode começar com time repetido na ordem: '
                    . implode(', ', draftNomesDosTimes($pdo, $repetidos))
                    . '. Cada time entra uma vez por rodada, na vaga da pick dele.']);
                exit;
            }

            /* TIME FALTANDO É PERGUNTA, NÃO TRAVA: a RISE tem 31 times e drafta
               com 30. Só conta quem tem pick de 1ª nesta classe. */
            if (empty($data['confirmar_faltando'])) {
                $stmtFalta = $pdo->prepare('SELECT DISTINCT t.id FROM teams t
                                              JOIN picks p ON p.original_team_id = t.id AND p.round = 1
                                                          AND CAST(p.season_year AS UNSIGNED) = ?
                                             WHERE t.league = ?
                                               AND NOT EXISTS (SELECT 1 FROM draft_order o
                                                                WHERE o.draft_session_id = ? AND o.round = 1
                                                                  AND o.original_team_id = t.id)');
                $stmtFalta->execute([draftAnoDasPicks($pdo, (int)$session['season_id']),
                                     (string)$session['league'], (int)$draftSessionId]);
                $faltam = array_map('intval', $stmtFalta->fetchAll(PDO::FETCH_COLUMN));
                if ($faltam) {
                    $nomes = implode(', ', draftNomesDosTimes($pdo, $faltam));
                    echo json_encode(['success' => false, 'faltando' => $nomes,
                        'error' => 'Fora da ordem do draft: ' . $nomes . '.']);
                    exit;
                }
            }

            /* AS PUNIÇÕES DE RECUO SÃO COBRADAS AQUI (09/12/2026).
               Esta é a única janela boa: a ordem já está fechada e ninguém
               escolheu, então dá pra reordenar sem desencontrar quem passou.
               Vale também pras penas aplicadas semanas atrás, quando não
               existia draft nenhum pra descer.
               @see backend/punicoes_regras.php */
            try {
                require_once __DIR__ . '/../backend/punicoes_regras.php';
                punicaoAplicarRecuosPendentes($pdo, (string)($session['league'] ?? ''), (int)$draftSessionId);
            } catch (Throwable $e) {
                // Começar o draft é o que importa: o recuo que falhar fica
                // pendente e é cobrado no próximo.
                error_log('[start_draft] recuos pendentes: ' . $e->getMessage());
            }

            $pdo->prepare('UPDATE draft_sessions SET status = "in_progress", started_at = NOW(), current_pick_started_at = NOW() WHERE id = ?')->execute([(int)$draftSessionId]);

            // Busca o primeiro time para notificar após resposta
            $stmtFirst = $pdo->prepare('SELECT team_id, round, pick_position FROM draft_order WHERE draft_session_id = ? AND picked_player_id IS NULL AND COALESCE(punida,0) = 0 ORDER BY round ASC, pick_position ASC LIMIT 1');
            $stmtFirst->execute([(int)$draftSessionId]);
            $firstPick = $stmtFirst->fetch(PDO::FETCH_ASSOC);

            echo json_encode(['success' => true, 'message' => 'Draft iniciado!']);
            if ($firstPick) {
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                try { notifyNextPick($pdo, (int)$firstPick['team_id'], (int)$firstPick['round'], (int)$firstPick['pick_position']); } catch (Exception $e) {}
            }
            break;

        /* ADMIN: AJUSTAR AS PICKS DE UM DRAFT JÁ ABERTO.
           A sincronização roda sozinha em três momentos — ao aplicar a ordem
           da loteria, ao abrir o draft e ao aceitar qualquer troca. Faltava o
           quarto: um draft que JÁ está rolando e ficou com a ordem errada.
           Isso acontece com troca aceita antes de a correção existir, ou com
           a ordem aplicada antes da troca. Sem esta ação, a única saída era
           reaplicar a ordem da loteria — o que reembaralha um draft em
           andamento e é remédio pior que a doença.
           É a mesma conta do "Revisar picks", só que gravando. */
        case 'ajustar_picks': {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }
            $sid = (int)($data['draft_session_id'] ?? 0);
            if (!$sid) { echo json_encode(['success' => false, 'error' => 'draft_session_id obrigatório']); exit; }

            $st = $pdo->prepare('SELECT league FROM draft_sessions WHERE id = ?');
            $st->execute([$sid]);
            $ligaSessao = (string)($st->fetchColumn() ?: '');
            if ($ligaSessao === '') { echo json_encode(['success' => false, 'error' => 'Sessão não encontrada']); exit; }

            $minhas = array_values(array_intersect(['ELITE','NEXT','RISE','ROOKIE'], getAdminLeagues($pdo, (int)$user['id'])));
            if (!in_array($ligaSessao, $minhas, true)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Você não administra a liga deste draft']);
                exit;
            }

            $r = draftSincronizarOrdem($pdo, $sid);
            $mexeu = (int)$r['donos'] + (int)$r['swaps'];
            $msg = $mexeu === 0
                ? 'Nada a ajustar: cada escolha já está com o dono certo.'
                : trim(($r['donos'] ? $r['donos'] . ' escolha(s) ajustada(s) por troca de pick. ' : '')
                     . ($r['swaps'] ? $r['swaps'] . ' escolha(s) trocada(s) por swap.' : ''));
            echo json_encode(['success' => true, 'ajustadas' => $mexeu, 'message' => $msg]);
            break;
        }

        // ADMIN: Finalizar draft manualmente
        case 'finalize_draft':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $draftSessionId = $data['draft_session_id'] ?? null;
            if (!$draftSessionId) {
                echo json_encode(['success' => false, 'error' => 'draft_session_id obrigatório']);
                exit;
            }

            $stmtSession = $pdo->prepare('SELECT * FROM draft_sessions WHERE id = ?');
            $stmtSession->execute([(int)$draftSessionId]);
            $session = $stmtSession->fetch(PDO::FETCH_ASSOC);
            if (!$session) {
                echo json_encode(['success' => false, 'error' => 'Sessão não encontrada']);
                exit;
            }

            /*
             * NA 2a RODADA, FINALIZAR TEM QUE RESOLVER AS PREFERENCIAS ANTES.
             *
             * Este botao chamava draftEncerrarSessao direto. Com o draft ao
             * vivo, alguem clicou nele faltando 12 minutos do prazo: a sessao
             * fechou, as 29 preferencias de 11 times foram ignoradas, e os 29
             * calouros cairam na free agency sem ninguem ter sido escolhido.
             * O force=true resolve na hora e ja encerra por dentro.
             */
            if ((int)$session['current_round'] === 2 && $session['status'] === 'in_progress') {
                /* @see draftRound2Antecipado — fechar antes da hora precisa
                   de uma confirmação dada depois de ver o que se perde. */
                $antec = draftRound2Antecipado($pdo, (int)$draftSessionId);
                if ($antec && empty($data['confirmar_antecipado'])) {
                    echo json_encode(['success' => false, 'antecipado' => $antec,
                        'error' => 'O relógio da 2ª rodada ainda está correndo.']);
                    exit;
                }
                resolveRound2MocksIfDue($pdo, (int)$draftSessionId, true);
            } else {
                draftEncerrarSessao($pdo, (int)$draftSessionId);
            }

            echo json_encode(['success' => true, 'message' => 'Draft finalizado!']);
            break;

        // ADMIN: Adicionar jogador ao draft pool
        case 'add_draft_player':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $draftSessionId = $data['draft_session_id'] ?? null;
            $name = trim((string)($data['name'] ?? ''));
            $position = strtoupper(trim((string)($data['position'] ?? '')));
            $age = (int)($data['age'] ?? 0);
            $ovr = (int)($data['ovr'] ?? 0);
            /* A ORDEM É OPCIONAL: sem ela o jogador entra solto e cai no fim do
               board, atrás de quem tem posição — que é o certo pra quem só quer
               pôr mais um nome no pool. */
            $ordemPedida = ($data['pick_hint'] ?? '') !== '' ? max(1, (int)$data['pick_hint']) : null;

            if (!$draftSessionId || $name === '' || $position === '' || $age <= 0 || $ovr <= 0) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }

            $stmtSession = $pdo->prepare('SELECT * FROM draft_sessions WHERE id = ?');
            $stmtSession->execute([(int)$draftSessionId]);
            $session = $stmtSession->fetch(PDO::FETCH_ASSOC);
            if (!$session) {
                echo json_encode(['success' => false, 'error' => 'Sessão não encontrada']);
                exit;
            }

            $seasonId = (int)$session['season_id'];

            require_once __DIR__ . '/../backend/draft_ordem.php';
            $pdo->beginTransaction();
            try {
                /* A VAGA SE ABRE ANTES DO INSERT. Na ordem contrária o novo
                   entra, vira "mais um no lugar 1" e o empurrão não sabe mais
                   quem estava lá antes — os dois desceriam juntos. */
                if ($ordemPedida !== null) draftOrdemAbrirVaga($pdo, 'pool', $seasonId, $ordemPedida);

                $stmt = $pdo->prepare('INSERT INTO draft_pool (season_id, name, position, age, ovr, pick_hint, draft_status) VALUES (?, ?, ?, ?, ?, ?, "available")');
                $stmt->execute([$seasonId, $name, $position, $age, $ovr, $ordemPedida]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('[draft] add_draft_player: ' . $e->getMessage());
                echo json_encode(['success' => false, 'error' => 'Não deu pra adicionar o jogador.']);
                exit;
            }

            echo json_encode(['success' => true, 'message' => 'Jogador adicionado ao draft!',
                              'ordem' => $ordemPedida]);
            break;

        // ADMIN: Importar jogadores em lote via CSV
        case 'import_draft_players':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $draftSessionId = $data['draft_session_id'] ?? null;
            $players = $data['players'] ?? [];

            if (!$draftSessionId || !is_array($players) || empty($players)) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }

            $stmtSession = $pdo->prepare('SELECT * FROM draft_sessions WHERE id = ?');
            $stmtSession->execute([(int)$draftSessionId]);
            $session = $stmtSession->fetch(PDO::FETCH_ASSOC);
            if (!$session) {
                echo json_encode(['success' => false, 'error' => 'Sessão não encontrada']);
                exit;
            }

            $seasonId = (int)$session['season_id'];
            $inserted = 0;
            $errors = [];
            $stmtInsert = $pdo->prepare('INSERT INTO draft_pool (season_id, name, position, age, ovr, pick_hint, notas, draft_status) VALUES (?, ?, ?, ?, ?, ?, ?, "available")');

            foreach ($players as $i => $p) {
                $pName     = trim((string)($p['name'] ?? ''));
                $pPosition = strtoupper(trim((string)($p['position'] ?? '')));
                $pAge      = (int)($p['age'] ?? 0);
                $pOvr      = (int)($p['ovr'] ?? 0);
                $pHintRaw  = $p['pick_hint'] ?? null;
                $pHint     = ($pHintRaw !== null && $pHintRaw !== '') ? (int)$pHintRaw : null;

                if ($pName === '' || $pPosition === '' || $pAge <= 0 || $pOvr <= 0) {
                    $errors[] = 'Linha ' . ($i + 2) . ': dados inválidos (nome=' . $pName . ', pos=' . $pPosition . ', age=' . $pAge . ', ovr=' . $pOvr . ')';
                    continue;
                }

                try {
                    /* As letrinhas vem junto quando a origem tem: sem isto o pool nascia
                           sem elas e a tela do draft nao tinha o que mostrar. */
                        $stmtInsert->execute([$seasonId, $pName, $pPosition, $pAge, $pOvr, $pHint,
                                              ($p['notas'] ?? null) ?: null]);
                    $inserted++;
                } catch (Exception $ex) {
                    $errors[] = 'Linha ' . ($i + 2) . ': ' . $ex->getMessage();
                }
            }

            echo json_encode([
                'success' => true,
                'inserted' => $inserted,
                'errors' => $errors,
                'message' => "$inserted jogador(es) importado(s)" . (count($errors) ? ' com ' . count($errors) . ' erro(s).' : '.'),
            ]);
            break;

        // JOGADOR/ADMIN: Fazer pick
        case 'make_pick':
            $draftSessionId = $data['draft_session_id'] ?? null;
            $playerId = $data['player_id'] ?? null;
            $teamIdOverride = $data['team_id'] ?? null; // Admin pode definir outro time
            $roundOverride = $isAdmin ? ($data['round'] ?? null) : null;
            $pickIdOverride = $isAdmin ? ($data['pick_id'] ?? null) : null;
            if (!$draftSessionId || !$playerId) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }

            $stmtSession = $pdo->prepare('SELECT * FROM draft_sessions WHERE id = ? AND status = "in_progress"');
            $stmtSession->execute([$draftSessionId]);
            $session = $stmtSession->fetch();
            if (!$session) {
                echo json_encode(['success' => false, 'error' => 'Draft não está em andamento']);
                exit;
            }

            $stmtSeasonNum = $pdo->prepare('SELECT season_number FROM seasons WHERE id = ?');
            $stmtSeasonNum->execute([$session['season_id']]);
            $draftSeasonNumber = (int)($stmtSeasonNum->fetchColumn() ?: 1);

            $currentPick = null;

            if ($isAdmin && $pickIdOverride) {
                $stmtPick = $pdo->prepare('SELECT * FROM draft_order WHERE id = ? AND draft_session_id = ? AND picked_player_id IS NULL');
                $stmtPick->execute([(int)$pickIdOverride, (int)$draftSessionId]);
                $currentPick = $stmtPick->fetch();
            }

            if (!$currentPick && $isAdmin && $roundOverride) {
                $roundOverride = (int)$roundOverride;

                if ($teamIdOverride) {
                    $stmtPick = $pdo->prepare(
                        'SELECT * FROM draft_order 
                         WHERE draft_session_id = ? AND round = ? AND team_id = ? AND picked_player_id IS NULL
                         ORDER BY pick_position ASC LIMIT 1'
                    );
                    $stmtPick->execute([(int)$draftSessionId, $roundOverride, (int)$teamIdOverride]);
                    $currentPick = $stmtPick->fetch();
                }

                if (!$currentPick) {
                    $stmtPick = $pdo->prepare(
                        'SELECT * FROM draft_order 
                         WHERE draft_session_id = ? AND round = ? AND picked_player_id IS NULL
                         ORDER BY pick_position ASC LIMIT 1'
                    );
                    $stmtPick->execute([(int)$draftSessionId, $roundOverride]);
                    $currentPick = $stmtPick->fetch();
                }
            }

            if (!$currentPick) {
                $stmtPick = $pdo->prepare('SELECT * FROM draft_order WHERE draft_session_id = ? AND round = ? AND pick_position = ? AND picked_player_id IS NULL');
                $stmtPick->execute([(int)$draftSessionId, (int)$session['current_round'], (int)$session['current_pick']]);
                $currentPick = $stmtPick->fetch();
            }

            if (!$currentPick) {
                echo json_encode(['success' => false, 'error' => 'Nenhuma pick pendente para a rodada informada']);
                exit;
            }

            /* VAGA PUNIDA NÃO ESCOLHE — nem pelo admin por engano.
               O avanço da vez já pula, então normalmente nem se chega aqui;
               esta é a trava pra quando a punição cai com o draft em
               andamento e a vaga dela é justamente a da vez. */
            if (!empty($currentPick['punida'])) {
                echo json_encode(['success' => false, 'error' =>
                    'Esta escolha foi perdida por punição — o time não escolhe nesta vaga.']);
                exit;
            }

            $targetTeamId = $isAdmin && $teamIdOverride ? (int)$teamIdOverride : (int)$currentPick['team_id'];
            if (!$isAdmin && (int)$currentPick['team_id'] !== (int)$team['id']) {
                echo json_encode(['success' => false, 'error' => 'Não é a sua vez de escolher']);
                exit;
            }

            $stmtPlayer = $pdo->prepare('SELECT * FROM draft_pool WHERE id = ? AND draft_status = "available"');
            $stmtPlayer->execute([(int)$playerId]);
            $player = $stmtPlayer->fetch();
            if (!$player) {
                echo json_encode(['success' => false, 'error' => 'Jogador não disponível']);
                exit;
            }

            try {
                $duplicateRoster = false;
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE draft_order SET picked_player_id = ?, picked_at = NOW(), team_id = ? WHERE id = ?')
                    ->execute([(int)$playerId, (int)$targetTeamId, (int)$currentPick['id']]);

                $stmtTotalRound = $pdo->prepare('SELECT COUNT(*) FROM draft_order WHERE draft_session_id = ? AND round = ?');
                $stmtTotalRound->execute([(int)$draftSessionId, (int)$currentPick['round']]);
                $roundSize = (int)$stmtTotalRound->fetchColumn();
                $pickNumber = (($currentPick['round'] - 1) * $roundSize) + $currentPick['pick_position'];

                $pdo->prepare('UPDATE draft_pool SET draft_status = "drafted", drafted_by_team_id = ?, draft_order = ? WHERE id = ?')
                    ->execute([(int)$targetTeamId, (int)$pickNumber, (int)$playerId]);
                draftCancelarWaiverDaSobra($pdo, (int)$playerId);
                // A pick que acabou de virar jogador nao pode mais ser negociada:
                // a proposta pendente que a inclui morre aqui, e nao so quando
                // alguem abrir a tela de trocas.
                cancelarTrocasComPickUsada($pdo, null, true);

                $playerName = trim((string)($player['name'] ?? ''));
                $stmtExisting = $pdo->prepare('SELECT id FROM players WHERE team_id = ? AND name = ? LIMIT 1');
                $stmtExisting->execute([(int)$targetTeamId, $playerName]);
                $existingPlayerId = $stmtExisting->fetchColumn();

                if ($existingPlayerId) {
                    $duplicateRoster = true;
                } else {
                    try {
                        $pdo->prepare('INSERT INTO players (team_id, drafted_by_team_id, drafted_season_number, draft_round, draft_pick_position, name, position, age, ovr, role, available_for_trade) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "Banco", 0)')
                            ->execute([(int)$targetTeamId, (int)$targetTeamId, $draftSeasonNumber, (int)$currentPick['round'], (int)$currentPick['pick_position'], $playerName, $player['position'], (int)$player['age'], (int)$player['ovr']]);
                    } catch (Exception $e) {
                        if (str_contains($e->getMessage(), 'unique_player_per_team')) {
                            $duplicateRoster = true;
                        } else {
                            throw $e;
                        }
                    }
                }

                $stmtNext = $pdo->prepare('SELECT round, pick_position FROM draft_order WHERE draft_session_id = ? AND picked_player_id IS NULL AND COALESCE(punida,0) = 0 ORDER BY round ASC, pick_position ASC LIMIT 1');
                $stmtNext->execute([(int)$draftSessionId]);
                $next = $stmtNext->fetch(PDO::FETCH_ASSOC);

                $nextTeamId = null;
                $nextRound = null;
                $nextPick = null;
                if ($next) {
                    $pdo->prepare('UPDATE draft_sessions SET current_round = ?, current_pick = ?, current_pick_started_at = NOW() WHERE id = ?')
                        ->execute([(int)$next['round'], (int)$next['pick_position'], (int)$draftSessionId]);
                    // Pega o team_id da próxima pick para notificar
                    $stmtNextTeam = $pdo->prepare('SELECT team_id FROM draft_order WHERE draft_session_id = ? AND round = ? AND pick_position = ? LIMIT 1');
                    $stmtNextTeam->execute([(int)$draftSessionId, (int)$next['round'], (int)$next['pick_position']]);
                    $nextTeamId = (int)($stmtNextTeam->fetchColumn() ?: 0);
                } else {
                    draftEncerrarSessao($pdo, (int)$draftSessionId);
                }

                $pdo->commit();

                $message = $duplicateRoster
                    ? 'Pick realizada! Jogador já existia no elenco e não foi duplicado.'
                    : 'Pick realizada!';
                echo json_encode(['success' => true, 'message' => $message, 'player' => $player]);
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

                /* Depois da resposta: o GM não espera o WhatsApp pra ver a
                   pick dele confirmada na tela. A função sai sozinha quando
                   não é 1ª rodada ou passou da 10ª. */
                try {
                    require_once __DIR__ . '/../backend/draft_bot.php';
                    draftBotAnunciarEscolha($pdo, (int)$draftSessionId,
                        (int)$currentPick['round'], (int)$currentPick['pick_position']);
                } catch (Throwable $e) {}

                if ($nextTeamId && isset($next)) {
                    try { notifyNextPick($pdo, $nextTeamId, (int)$next['round'], (int)$next['pick_position']); } catch (Exception $e) {}
                }
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                echo json_encode(['success' => false, 'error' => 'Erro ao fazer pick']);
            }
            break;

        // 2ª rodada: dono da pick (ou admin, pra qualquer pick) deixa/troca o mock dela —
        // upsert, só pode setar em pick ainda não resolvida.
        /* 2ª RODADA: ESCOLHA IMEDIATA, QUEM PEGAR PRIMEIRO PEGOU.
           Quando a 1ª rodada acaba, todas as vagas da 2ª abrem de uma vez e
           não há ordem de vez: cada dono clica na SUA vaga e leva o jogador
           na hora. Por 20 minutos.

           Isto substitui o mock, que guardava a intenção e só resolvia no
           fim do prazo — e resolvia pela ORDEM DA PICK, não por quem chegou
           antes. Eram duas regras diferentes com o mesmo nome.

           A disputa é decidida pelo BANCO, não por quem o PHP atende
           primeiro: o jogador é tomado com um UPDATE condicionado a ainda
           estar disponível, e quem não afetar nenhuma linha perdeu a
           corrida. Um SELECT antes do UPDATE deixaria a janela aberta pros
           dois cliques passarem. */
        case 'pick_round2': {
            $draftOrderId = (int)($data['draft_order_id'] ?? 0);
            $playerId     = (int)($data['player_id'] ?? 0);
            if (!$draftOrderId || !$playerId) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }

            $st = $pdo->prepare('SELECT o.*, s.season_id, s.current_round, s.status AS sessao_status,
                                        s.round2_mock_deadline
                                   FROM draft_order o
                                   JOIN draft_sessions s ON s.id = o.draft_session_id
                                  WHERE o.id = ?');
            $st->execute([$draftOrderId]);
            $vaga = $st->fetch(PDO::FETCH_ASSOC);
            if (!$vaga || (int)$vaga['round'] !== 2) {
                echo json_encode(['success' => false, 'error' => 'Escolha de 2ª rodada não encontrada']);
                exit;
            }
            if ($vaga['sessao_status'] !== 'in_progress' || (int)$vaga['current_round'] !== 2) {
                echo json_encode(['success' => false, 'error' => 'A 2ª rodada ainda não está aberta']);
                exit;
            }
            if (!$isAdmin && !empty($vaga['round2_mock_deadline'])
                && strtotime($vaga['round2_mock_deadline']) <= time()) {
                echo json_encode(['success' => false, 'error' => 'O prazo da 2ª rodada acabou']);
                exit;
            }
            if (!$isAdmin && (int)$vaga['team_id'] !== (int)($team['id'] ?? 0)) {
                echo json_encode(['success' => false, 'error' => 'Esta escolha não é do seu time']);
                exit;
            }
            if ($vaga['picked_player_id'] !== null) {
                echo json_encode(['success' => false, 'error' => 'Esta escolha já foi feita']);
                exit;
            }

            $stSeason = $pdo->prepare('SELECT season_number FROM seasons WHERE id = ?');
            $stSeason->execute([(int)$vaga['season_id']]);
            $draftSeasonNumber = (int)($stSeason->fetchColumn() ?: 1);

            $stTam = $pdo->prepare('SELECT COUNT(*) FROM draft_order WHERE draft_session_id = ? AND round = 1');
            $stTam->execute([(int)$vaga['draft_session_id']]);
            $vagasR1 = (int)$stTam->fetchColumn();
            $numeroCorrido = $vagasR1 + (int)$vaga['pick_position'];
            $timeId = (int)$vaga['team_id'];

            $pdo->beginTransaction();
            try {
                // A CORRIDA SE DECIDE AQUI. Só afeta linha se o jogador ainda
                // estiver livre; zero linhas quer dizer que outro time clicou
                // primeiro, e nada mais acontece.
                $tomou = $pdo->prepare('UPDATE draft_pool
                                           SET draft_status = "drafted", drafted_by_team_id = ?, draft_order = ?
                                         WHERE id = ? AND draft_status = "available"');
                $tomou->execute([$timeId, $numeroCorrido, $playerId]);
                if ($tomou->rowCount() === 0) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    echo json_encode(['success' => false, 'error' => 'Alguém pegou esse jogador primeiro.']);
                    exit;
                }

                // E a vaga também só é preenchida se ainda estiver vazia —
                // dois cliques no mesmo card não viram duas escolhas.
                $ocupa = $pdo->prepare('UPDATE draft_order SET picked_player_id = ?, picked_at = NOW()
                                         WHERE id = ? AND picked_player_id IS NULL');
                $ocupa->execute([$playerId, $draftOrderId]);
                if ($ocupa->rowCount() === 0) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    echo json_encode(['success' => false, 'error' => 'Esta escolha já foi feita']);
                    exit;
                }

                // Só depois das duas travas: se qualquer uma barrou, a escolha
                // não aconteceu e o waiver dele tem que continuar de pé.
                draftCancelarWaiverDaSobra($pdo, (int)$playerId);
                // A pick que acabou de virar jogador nao pode mais ser negociada:
                // a proposta pendente que a inclui morre aqui, e nao so quando
                // alguem abrir a tela de trocas.
                cancelarTrocasComPickUsada($pdo, null, true);

                $stPl = $pdo->prepare('SELECT * FROM draft_pool WHERE id = ?');
                $stPl->execute([$playerId]);
                $player = $stPl->fetch(PDO::FETCH_ASSOC) ?: [];
                $nome = trim((string)($player['name'] ?? ''));

                $stJa = $pdo->prepare('SELECT id FROM players WHERE team_id = ? AND name = ? LIMIT 1');
                $stJa->execute([$timeId, $nome]);
                $duplicado = (bool)$stJa->fetchColumn();
                if (!$duplicado) {
                    try {
                        $pdo->prepare('INSERT INTO players (team_id, drafted_by_team_id, drafted_season_number, draft_round, draft_pick_position, name, position, age, ovr, role, available_for_trade) VALUES (?, ?, ?, 2, ?, ?, ?, ?, ?, "Banco", 0)')
                            ->execute([$timeId, $timeId, $draftSeasonNumber, (int)$vaga['pick_position'],
                                       $nome, $player['position'] ?? null, (int)($player['age'] ?? 0), (int)($player['ovr'] ?? 0)]);
                    } catch (Exception $e) {
                        if (!str_contains($e->getMessage(), 'unique_player_per_team')) throw $e;
                        $duplicado = true;
                    }
                }

                // Preencheu a última vaga: o draft acabou. A 2ª é sempre a
                // última rodada, então não há pra onde avançar o ponteiro.
                $stFalta = $pdo->prepare('SELECT COUNT(*) FROM draft_order
                                           WHERE draft_session_id = ? AND picked_player_id IS NULL');
                $stFalta->execute([(int)$vaga['draft_session_id']]);
                if ((int)$stFalta->fetchColumn() === 0) {
                    draftEncerrarSessao($pdo, (int)$vaga['draft_session_id']);
                }

                $pdo->commit();
                echo json_encode([
                    'success' => true,
                    'message' => $duplicado
                        ? 'Escolha feita! O jogador já existia no elenco e não foi duplicado.'
                        : 'Escolha feita: ' . $nome . '.',
                    'player'  => $player,
                ]);
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('[draft/pick_round2] ' . $e->getMessage());
                echo json_encode(['success' => false, 'error' => 'Erro ao registrar a escolha']);
            }
            break;
        }

        case 'submit_round2_mock':
            $draftOrderId = $data['draft_order_id'] ?? null;
            $playerId = $data['player_id'] ?? null;
            if (!$draftOrderId || !$playerId) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }
            $stmtPick = $pdo->prepare('SELECT * FROM draft_order WHERE id = ? AND round = 2 AND picked_player_id IS NULL');
            $stmtPick->execute([(int)$draftOrderId]);
            $pick = $stmtPick->fetch(PDO::FETCH_ASSOC);
            if (!$pick) {
                echo json_encode(['success' => false, 'error' => 'Pick não encontrada ou já resolvida']);
                exit;
            }
            if (!$isAdmin && (!$team || (int)$pick['team_id'] !== (int)$team['id'])) {
                echo json_encode(['success' => false, 'error' => 'Essa pick não é sua']);
                exit;
            }
            $stmtPlayer = $pdo->prepare('SELECT id FROM draft_pool WHERE id = ? AND draft_status = "available"');
            $stmtPlayer->execute([(int)$playerId]);
            if (!$stmtPlayer->fetch()) {
                echo json_encode(['success' => false, 'error' => 'Jogador não disponível']);
                exit;
            }
            /*
             * A ordem da preferência importa: 1 é quem ele quer, 2 e 3 são o
             * plano B e C se alguém com pick melhor levar o primeiro.
             * Sem `preferencia` no corpo, vale 1 — é o que o cliente antigo
             * manda, e continua significando "minha escolha".
             */
            $pref = (int)($data['preferencia'] ?? 1);
            if ($pref < 1 || $pref > ROUND2_PREFERENCIAS) {
                echo json_encode(['success' => false, 'error' => 'Preferência inválida']);
                exit;
            }

            // O mesmo jogador não pode ocupar duas preferências da MESMA vaga:
            // seria gastar o plano B com quem já é o plano A.
            $stmtDup = $pdo->prepare('SELECT preferencia FROM draft_round2_mocks
                                       WHERE draft_order_id = ? AND player_id = ? AND preferencia <> ?');
            $stmtDup->execute([(int)$draftOrderId, (int)$playerId, $pref]);
            if ($outra = $stmtDup->fetchColumn()) {
                echo json_encode(['success' => false,
                    'error' => 'Esse jogador já é a sua ' . (int)$outra . 'ª opção nesta pick.']);
                exit;
            }

            $pdo->prepare(
                'INSERT INTO draft_round2_mocks (draft_order_id, team_id, player_id, preferencia) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE player_id = VALUES(player_id), created_at = NOW()'
            )->execute([(int)$draftOrderId, (int)$pick['team_id'], (int)$playerId, $pref]);
            echo json_encode(['success' => true, 'message' => $pref . 'ª opção salva!']);
            break;

        // 2ª rodada: dono da pick (ou admin) remove o mock dela
        case 'cancel_round2_mock':
            $draftOrderId = $data['draft_order_id'] ?? null;
            if (!$draftOrderId) {
                echo json_encode(['success' => false, 'error' => 'draft_order_id obrigatório']);
                exit;
            }
            $stmtPick = $pdo->prepare('SELECT team_id FROM draft_order WHERE id = ? AND round = 2');
            $stmtPick->execute([(int)$draftOrderId]);
            $ownerTeamId = $stmtPick->fetchColumn();
            if (!$ownerTeamId) {
                echo json_encode(['success' => false, 'error' => 'Pick não encontrada']);
                exit;
            }
            if (!$isAdmin && (!$team || (int)$ownerTeamId !== (int)$team['id'])) {
                echo json_encode(['success' => false, 'error' => 'Essa pick não é sua']);
                exit;
            }
            /* Com `preferencia`, tira só aquela opção; sem, limpa a lista
               inteira da vaga — que é o que o botão antigo fazia e continua
               sendo o caminho de "desisti dessa pick". */
            $prefApagar = isset($data['preferencia']) ? (int)$data['preferencia'] : 0;
            if ($prefApagar >= 1 && $prefApagar <= ROUND2_PREFERENCIAS) {
                $pdo->prepare('DELETE FROM draft_round2_mocks WHERE draft_order_id = ? AND preferencia = ?')
                    ->execute([(int)$draftOrderId, $prefApagar]);
                echo json_encode(['success' => true, 'message' => $prefApagar . 'ª opção removida']);
            } else {
                $pdo->prepare('DELETE FROM draft_round2_mocks WHERE draft_order_id = ?')->execute([(int)$draftOrderId]);
                echo json_encode(['success' => true, 'message' => 'Escolhas removidas']);
            }
            break;

        // ADMIN: força a resolução da rodada 2 agora, sem esperar os 20min do relógio
        case 'resolve_round2_now':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }
            $draftSessionId = $data['draft_session_id'] ?? null;
            if (!$draftSessionId) {
                echo json_encode(['success' => false, 'error' => 'draft_session_id obrigatório']);
                exit;
            }
            /* Mesma trava do "Finalizar draft": o botão é o mesmo tiro.
               @see draftRound2Antecipado */
            $antec = draftRound2Antecipado($pdo, (int)$draftSessionId);
            if ($antec && empty($data['confirmar_antecipado'])) {
                echo json_encode(['success' => false, 'antecipado' => $antec,
                    'error' => 'O relógio da 2ª rodada ainda está correndo.']);
                exit;
            }
            resolveRound2MocksIfDue($pdo, (int)$draftSessionId, true);
            echo json_encode(['success' => true, 'message' => 'Rodada 2 resolvida!']);
            break;

// ADMIN: Preencher pick de draft passado/completado
        case 'fill_past_pick':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $pickId = $data['pick_id'] ?? null;
            $playerId = $data['player_id'] ?? null;
            $draftSessionId = $data['draft_session_id'] ?? null;
            if (!$pickId || !$playerId || !$draftSessionId) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }

            try {
                $duplicateRoster = false;
                $pdo->beginTransaction();

                $stmtPick = $pdo->prepare('SELECT * FROM draft_order WHERE id = ?');
                $stmtPick->execute([(int)$pickId]);
                $pick = $stmtPick->fetch();
                if (!$pick) {
                    throw new Exception('Pick não encontrada');
                }

                $stmtPlayer = $pdo->prepare('SELECT * FROM draft_pool WHERE id = ? AND draft_status = "available"');
                $stmtPlayer->execute([(int)$playerId]);
                $player = $stmtPlayer->fetch();
                if (!$player) {
                    throw new Exception('Jogador não disponível no draft pool');
                }

                $stmtSession = $pdo->prepare('SELECT * FROM draft_sessions WHERE id = ?');
                $stmtSession->execute([(int)$draftSessionId]);
                $session = $stmtSession->fetch();
                if (!$session) {
                    throw new Exception('Sessão de draft não encontrada');
                }

                $stmtSeasonNum2 = $pdo->prepare('SELECT season_number FROM seasons WHERE id = ?');
                $stmtSeasonNum2->execute([$session['season_id']]);
                $batchDraftSeasonNumber = (int)($stmtSeasonNum2->fetchColumn() ?: 1);

                $pdo->prepare('UPDATE draft_order SET picked_player_id = ?, picked_at = NOW() WHERE id = ?')->execute([(int)$playerId, (int)$pickId]);

                $stmtTotalRound = $pdo->prepare('SELECT COUNT(*) FROM draft_order WHERE draft_session_id = ? AND round = ?');
                $stmtTotalRound->execute([(int)$draftSessionId, (int)$pick['round']]);
                $roundSize = (int)$stmtTotalRound->fetchColumn();
                $pickNumber = (($pick['round'] - 1) * $roundSize) + $pick['pick_position'];

                $pdo->prepare('UPDATE draft_pool SET draft_status = "drafted", drafted_by_team_id = ?, draft_order = ? WHERE id = ?')
                    ->execute([(int)$pick['team_id'], (int)$pickNumber, (int)$playerId]);
                draftCancelarWaiverDaSobra($pdo, (int)$playerId);
                // A pick que acabou de virar jogador nao pode mais ser negociada:
                // a proposta pendente que a inclui morre aqui, e nao so quando
                // alguem abrir a tela de trocas.
                cancelarTrocasComPickUsada($pdo, null, true);

                $playerName = trim((string)($player['name'] ?? ''));
                try {
                    $pdo->prepare('INSERT INTO players (team_id, drafted_by_team_id, drafted_season_number, draft_round, draft_pick_position, name, position, age, ovr, role, available_for_trade) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "Banco", 0)')
                        ->execute([(int)$pick['team_id'], (int)$pick['team_id'], $batchDraftSeasonNumber, (int)$pick['round'], (int)$pick['pick_position'], $playerName, $player['position'], (int)$player['age'], (int)$player['ovr']]);
                } catch (Exception $e) {
                    if (str_contains($e->getMessage(), 'unique_player_per_team')) {
                        $duplicateRoster = true;
                    } else {
                        throw $e;
                    }
                }

                $nextTeamId = null;
                if (($session['status'] ?? '') === 'in_progress'
                    && (int)$pick['round'] === (int)$session['current_round']
                    && (int)$pick['pick_position'] === (int)$session['current_pick']) {

                    $nextPick = (int)$session['current_pick'] + 1;
                    $nextRound = (int)$session['current_round'];

                    $stmtCount = $pdo->prepare('SELECT COUNT(*) as total FROM draft_order WHERE draft_session_id = ? AND round = ?');
                    $stmtCount->execute([(int)$draftSessionId, (int)$nextRound]);
                    $totalPicks = (int)($stmtCount->fetch()['total'] ?? 0);

                    if ($nextPick > $totalPicks) {
                        $nextRound++;
                        $nextPick = 1;
                        if ($nextRound > (int)$session['total_rounds']) {
                            draftEncerrarSessao($pdo, (int)$draftSessionId);
                        } else {
                            $pdo->prepare('UPDATE draft_sessions SET current_round = ?, current_pick = ?, current_pick_started_at = NOW() WHERE id = ?')
                                ->execute([(int)$nextRound, (int)$nextPick, (int)$draftSessionId]);
                            $stmtNextTeam = $pdo->prepare('SELECT team_id FROM draft_order WHERE draft_session_id = ? AND round = ? AND pick_position = ? LIMIT 1');
                            $stmtNextTeam->execute([(int)$draftSessionId, (int)$nextRound, (int)$nextPick]);
                            $nextTeamId = (int)($stmtNextTeam->fetchColumn() ?: 0);
                        }
                    } else {
                        $pdo->prepare('UPDATE draft_sessions SET current_pick = ?, current_pick_started_at = NOW() WHERE id = ?')
                            ->execute([(int)$nextPick, (int)$draftSessionId]);
                        $stmtNextTeam = $pdo->prepare('SELECT team_id FROM draft_order WHERE draft_session_id = ? AND round = ? AND pick_position = ? LIMIT 1');
                        $stmtNextTeam->execute([(int)$draftSessionId, (int)$nextRound, (int)$nextPick]);
                        $nextTeamId = (int)($stmtNextTeam->fetchColumn() ?: 0);
                    }
                }

                $pdo->commit();
                $message = $duplicateRoster
                    ? 'Pick preenchida! Jogador já existia no elenco e não foi duplicado.'
                    : 'Pick preenchida!';
                echo json_encode(['success' => true, 'message' => $message, 'player' => $player]);
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

                // O admin preenchendo pelo time conta como escolha: pra quem
                // lê o grupo, o que importa é que a pick saiu.
                try {
                    require_once __DIR__ . '/../backend/draft_bot.php';
                    draftBotAnunciarEscolha($pdo, (int)$draftSessionId,
                        (int)$pick['round'], (int)$pick['pick_position']);
                } catch (Throwable $e) {}

                if ($nextTeamId) {
                    try { notifyNextPick($pdo, $nextTeamId, (int)$nextRound, (int)$nextPick); } catch (Exception $e) {}
                }
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                echo json_encode(['success' => false, 'error' => 'Erro interno do servidor.']);
            }
            break;

        // ADMIN: Resetar draft
        case 'reset_draft':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }

            $draftSessionId = $data['draft_session_id'] ?? null;
            try {
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE draft_order SET picked_player_id = NULL, picked_at = NULL WHERE draft_session_id = ?')->execute([(int)$draftSessionId]);
                $pdo->prepare('UPDATE draft_sessions SET status = "setup", current_round = 1, current_pick = 1, started_at = NULL WHERE id = ?')->execute([(int)$draftSessionId]);

                $stmtSession = $pdo->prepare('SELECT season_id FROM draft_sessions WHERE id = ?');
                $stmtSession->execute([(int)$draftSessionId]);
                $session = $stmtSession->fetch();
                $pdo->prepare('UPDATE draft_pool SET draft_status = "available", drafted_by_team_id = NULL, draft_order = NULL WHERE season_id = ?')->execute([(int)$session['season_id']]);

                $pdo->commit();
                echo json_encode(['success' => true, 'message' => 'Draft resetado']);
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                echo json_encode(['success' => false, 'error' => 'Erro ao resetar']);
            }
            break;

        /* MOVER UM JOGADOR DE UMA ESCOLHA PRA OUTRA.
           Existe porque corrigir um draft errado não é preencher vaga vazia: é
           tirar o jogador de quem levou por engano e pôr em quem devia ter
           levado. Fazer isso com as ações soltas (reverter aqui, preencher
           ali) exigia acertar a ordem, e errá-la deixava o mesmo jogador em
           duas picks ou dois jogadores na mesma.

           Aqui é uma transação só, e ela cobre os três casos de uma vez:
             - o jogador estava em OUTRA pick   -> aquela pick fica vazia;
             - a pick de destino tinha alguém   -> esse alguém volta pro pool;
             - o jogador estava livre no pool   -> só entra.

           O que o servidor NÃO decide: quem preenche a vaga que ficou aberta.
           Isso é escolha de liga, e some pra tela como um buraco visível — que
           é melhor do que o código escolher por conta. */
        case 'move_player_to_pick':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }
            $destinoId = (int)($data['pick_id'] ?? 0);
            $playerId  = (int)($data['player_id'] ?? 0);
            if (!$destinoId || !$playerId) {
                echo json_encode(['success' => false, 'error' => 'pick_id e player_id são obrigatórios']);
                exit;
            }
            try {
                require_once __DIR__ . '/../backend/draft_edicao.php';
                $r = draftMoverJogadorParaPick($pdo, $destinoId, $playerId, (int)($user['id'] ?? 0));
                echo json_encode($r);
            } catch (Throwable $e) {
                error_log('[move_player_to_pick] ' . $e->getMessage());
                http_response_code(500);
                echo json_encode(['success' => false, 'error' => 'Erro ao mover o jogador.']);
            }
            break;

        case 'revert_pick':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }
            $pickId = (int)($data['pick_id'] ?? 0);
            if (!$pickId) {
                echo json_encode(['success' => false, 'error' => 'pick_id obrigatório']);
                exit;
            }
            try {
                // Busca a pick e o jogador draftado
                $stmtPick = $pdo->prepare('SELECT do_.*, dp.name AS pool_name, dp.position AS pool_pos FROM draft_order do_ JOIN draft_pool dp ON dp.id = do_.picked_player_id WHERE do_.id = ? AND do_.picked_player_id IS NOT NULL LIMIT 1');
                $stmtPick->execute([$pickId]);
                $pick = $stmtPick->fetch(PDO::FETCH_ASSOC);
                if (!$pick) {
                    echo json_encode(['success' => false, 'error' => 'Pick não encontrada ou ainda não foi realizada']);
                    exit;
                }

                // Temporada do draft (junto com round/pick_position identifica a linha certa em
                // players — o mesmo time pode ter feito a pick #X da rodada Y em anos diferentes).
                $stmtSeasonNum = $pdo->prepare('SELECT s.season_number FROM draft_sessions ds JOIN seasons s ON s.id = ds.season_id WHERE ds.id = ?');
                $stmtSeasonNum->execute([(int)$pick['draft_session_id']]);
                $revertSeasonNumber = $stmtSeasonNum->fetchColumn();
                $revertSeasonNumber = ($revertSeasonNumber === false) ? null : $revertSeasonNumber;

                $pdo->beginTransaction();
                // Remove o jogador do elenco (apenas se foi inserido por este draft).
                // Casa por identificadores estáveis da própria pick (time + rodada + posição +
                // temporada), não por nome: se o nome do jogador foi editado depois do draft, um
                // match por nome não acha a linha, o DELETE não remove ninguém, o slot volta a
                // "disponível" no pool e o jogador some do time — abrindo brecha pra draft
                // duplicado do mesmo jogador. draft_round/draft_pick_position/drafted_season_number
                // são gravados em players no momento do pick (make_pick/fill_past_pick/check_autopick).
                $stmtDeletePlayer = $pdo->prepare('
                    DELETE FROM players
                    WHERE team_id = ? AND drafted_by_team_id = ?
                      AND draft_round = ? AND draft_pick_position = ?
                      AND (drafted_season_number = ? OR ? IS NULL)
                    LIMIT 1
                ');
                $stmtDeletePlayer->execute([
                    (int)$pick['team_id'], (int)$pick['team_id'],
                    (int)$pick['round'], (int)$pick['pick_position'],
                    $revertSeasonNumber, $revertSeasonNumber,
                ]);

                // Fallback pra elencos legados sem draft_round/draft_pick_position preenchidos
                // (players inseridos antes dessas colunas existirem): casa pelo nome, como antes.
                if ($stmtDeletePlayer->rowCount() === 0) {
                    $pdo->prepare('DELETE FROM players WHERE team_id = ? AND drafted_by_team_id = ? AND name = ? LIMIT 1')
                        ->execute([(int)$pick['team_id'], (int)$pick['team_id'], $pick['pool_name']]);
                }
                // Devolve ao pool
                $pdo->prepare('UPDATE draft_pool SET draft_status = "available", drafted_by_team_id = NULL, draft_order = NULL WHERE id = ?')
                    ->execute([(int)$pick['picked_player_id']]);
                // Limpa a pick
                $pdo->prepare('UPDATE draft_order SET picked_player_id = NULL, picked_at = NULL WHERE id = ?')
                    ->execute([$pickId]);
                $pdo->commit();
                echo json_encode(['success' => true, 'message' => "{$pick['pool_name']} devolvido ao pool."]);
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                echo json_encode(['success' => false, 'error' => 'Erro']);
            }
            break;

        case 'set_current_pick':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }
            $draftSessionId = (int)($data['draft_session_id'] ?? 0);
            $round          = (int)($data['round'] ?? 1);
            $pickPosition   = (int)($data['pick_position'] ?? 1);
            if (!$draftSessionId || !$round || !$pickPosition) {
                echo json_encode(['success' => false, 'error' => 'Dados incompletos']);
                exit;
            }
            try {
                // Checagens explicitas: rowCount() nao serve aqui porque o MySQL
                // devolve 0 tambem quando a escolha ja e a atual (valor inalterado).
                $stmtChk = $pdo->prepare('SELECT status FROM draft_sessions WHERE id = ?');
                $stmtChk->execute([$draftSessionId]);
                $status = $stmtChk->fetchColumn();
                if ($status === false) {
                    echo json_encode(['success' => false, 'error' => 'Draft não encontrado']);
                    exit;
                }
                if ($status !== 'in_progress') {
                    echo json_encode(['success' => false, 'error' => 'O draft precisa estar em andamento para definir a escolha atual']);
                    exit;
                }

                $stmtSlot = $pdo->prepare('SELECT picked_player_id FROM draft_order WHERE draft_session_id = ? AND round = ? AND pick_position = ?');
                $stmtSlot->execute([$draftSessionId, $round, $pickPosition]);
                $slot = $stmtSlot->fetch(PDO::FETCH_ASSOC);
                if (!$slot) {
                    echo json_encode(['success' => false, 'error' => "Não existe escolha #{$pickPosition} na rodada {$round}"]);
                    exit;
                }
                if ($slot['picked_player_id'] !== null) {
                    echo json_encode(['success' => false, 'error' => "A escolha #{$pickPosition} já foi feita; reverta ela antes de voltar o draft para lá"]);
                    exit;
                }

                $pdo->prepare('UPDATE draft_sessions SET current_round = ?, current_pick = ?, current_pick_started_at = NOW() WHERE id = ?')
                    ->execute([$round, $pickPosition, $draftSessionId]);
                echo json_encode(['success' => true, 'message' => "Escolha atual definida: Rodada {$round} · #{$pickPosition}"]);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'error' => 'Erro']);
            }
            break;

        // ADMIN: agenda (ou limpa, se vier vazio) o relógio da 1ª rodada — a partir dessa
        // data/hora, a pick atual passa a ter o prazo curto (fallback pela ordem geral se a fila
        // pessoal do time não resolver), em vez do prazo de 30min de sempre.
        case 'set_round1_clock':
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Apenas administradores']);
                exit;
            }
            $draftSessionId = (int)($data['draft_session_id'] ?? 0);
            if (!$draftSessionId) {
                echo json_encode(['success' => false, 'error' => 'draft_session_id obrigatório']);
                exit;
            }
            $rawValue = trim((string)($data['round1_clock_start_at'] ?? ''));
            $clockValue = null;
            if ($rawValue !== '') {
                $ts = strtotime($rawValue);
                if ($ts === false) {
                    echo json_encode(['success' => false, 'error' => 'Data/hora inválida']);
                    exit;
                }
                $clockValue = date('Y-m-d H:i:s', $ts);
            }
            /* MUDAR A HORA APAGA O QUE JÁ FOI DITO.
               O aviso da meia hora e o anúncio da abertura saem uma vez só,
               marcados na própria sessão. Adiar o relógio sem limpar as marcas
               deixaria a liga sem aviso nenhum na hora nova — e o grupo já
               teria ouvido um horário que não vale mais.

               `clock_manual_off` é o que segura o relógio automático: sem ela,
               remover na mão não adiantaria nada, porque o tick veria a coluna
               vazia e armaria o relógio de novo no segundo seguinte. */
            require_once dirname(__DIR__) . '/backend/draft_relogio.php';
            draftRelogioColunas($pdo);
            try {
                $pdo->exec("ALTER TABLE draft_sessions ADD COLUMN IF NOT EXISTS clock_manual_off DATETIME NULL");
            } catch (Throwable $e) { /* já existe */ }

            $pdo->prepare('UPDATE draft_sessions
                              SET round1_clock_start_at = ?, clock_manual_off = ?,
                                  clock_aviso_em = NULL, clock_abertura_em = NULL, vez_anunciada = NULL
                            WHERE id = ?')
                ->execute([$clockValue, $clockValue === null ? date('Y-m-d H:i:s') : null, $draftSessionId]);

            // Marcou pra agora (o botão "Começar agora"): o relógio já abre
            // nesta chamada, em vez de esperar o próximo pulso do worker.
            if ($clockValue !== null && strtotime($clockValue) <= time()) {
                try { draftRelogioSessao($pdo, $draftSessionId); }
                catch (Throwable $e) { error_log('[draft-relogio] ao começar agora: ' . $e->getMessage()); }
            }

            echo json_encode([
                'success' => true,
                'message' => $clockValue
                    ? (strtotime($clockValue) <= time()
                        ? 'Relógio começou — o bot já está chamando o time da vez.'
                        : "Relógio da 1ª rodada marcado para {$clockValue}")
                    : 'Relógio removido — ele não nasce mais sozinho neste draft.',
                'round1_clock_start_at' => $clockValue,
            ]);
            break;

        default:
            echo json_encode(['success' => false, 'error' => 'Ação inválida']);
    }
    exit;
}

echo json_encode(['success' => false, 'error' => 'Método não suportado']);

?>
