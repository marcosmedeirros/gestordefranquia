<?php
/**
 * OS PONTOS DA TEMPORADA EM ANDAMENTO, ao vivo no ranking.
 *
 * Pedido do Marcos em 23/12/2026: o ranking só mexia no registro final, com
 * os playoffs decididos. Agora ele anda junto com o preenchimento:
 *   · 1º botão (temporada regular): posição + prêmios + NBA Cup;
 *   · cada rodada marcada no chaveamento: os pontos de playoff.
 *
 * NUNCA SOMA PONTO A MAIS, e a garantia é o jeito de gravar: a conta da
 * temporada é refeita INTEIRA a cada vez e escrita por cima (não "+1"), e o
 * acumulado do time anda só a diferença. Desmarcar um vencedor devolve.
 *
 * Só escreve em team_ranking_points / team_season_points. NÃO toca em
 * playoff_results, season_awards nem season_history: é por eles que o site
 * sabe que a temporada FECHOU, e quem os grava é só o registro final.
 */

require_once __DIR__ . '/pontuacao_ranking.php';

/**
 * A etapa de cada time segundo o chaveamento marcado até agora.
 *
 * Uma vitória só vale se o time venceu a rodada anterior: chaveamento salvo
 * com sobra de uma marcação antiga não pode render ponto.
 *
 * @return array<int,string> team_id => chave de PONTOS_PLAYOFF
 */
function pontosParciaisEtapas(?array $bracket): array
{
    if (!$bracket) return [];
    $etapa = [];
    $venceu = static function ($m): int {
        if (!is_array($m) || empty($m['w'])) return 0;
        $w = (int)$m['w'];
        return in_array($w, [(int)($m['t1']['id'] ?? 0), (int)($m['t2']['id'] ?? 0)], true) ? $w : 0;
    };

    $finalistas = [];
    foreach (['leste', 'oeste'] as $conf) {
        $c = $bracket[$conf] ?? null;
        if (!is_array($c)) continue;
        $vivos = [];
        foreach (array_slice((array)($c['r1'] ?? []), 0, 4) as $m) {
            foreach (['t1', 't2'] as $lado) {
                $id = (int)($m[$lado]['id'] ?? 0);
                if ($id > 0) $etapa[$id] = 'first_round';
            }
            if ($w = $venceu($m)) { $vivos[$w] = true; $etapa[$w] = 'second_round'; }
        }
        $semis = [];
        foreach (array_slice((array)($c['r2'] ?? []), 0, 2) as $m) {
            $w = $venceu($m);
            if ($w && isset($vivos[$w])) { $semis[$w] = true; $etapa[$w] = 'conference_final'; }
        }
        $w = $venceu($c['cf'] ?? null);
        if ($w && isset($semis[$w])) { $finalistas[$w] = true; $etapa[$w] = 'runner_up'; }
    }
    $w = $venceu($bracket['final'] ?? null);
    if ($w && isset($finalistas[$w]) && count($finalistas) === 2) $etapa[$w] = 'champion';

    return $etapa;
}

/**
 * A conta inteira da temporada, time a time. Função pura: não lê nem grava.
 *
 * @param array<int,int> $posicoes team_id => posição na conferência
 * @return array<int,array{pos:int,regular:int,etapa:?string,playoff:int,premios:int,pts_premios:int}>
 */
function pontosParciaisCalcular(string $liga, array $posicoes, array $form, ?array $bracket): array
{
    $etapas = pontosParciaisEtapas($bracket);

    $premios = [];
    $ptsPremios = [];
    foreach (PREMIOS_QUE_PONTUAM as $p) {
        $tid = (int)($form[$p . '_team_id'] ?? 0);
        if ($tid <= 0) continue;
        $premios[$tid]    = ($premios[$tid] ?? 0) + 1;
        $ptsPremios[$tid] = ($ptsPremios[$tid] ?? 0) + PONTOS_POR_PREMIO;
    }
    $copa = strtoupper($liga) === 'ELITE' ? (int)($form['nba_cup_team_id'] ?? 0) : 0;
    if ($copa > 0) {
        $premios[$copa]    = ($premios[$copa] ?? 0) + 1;
        $ptsPremios[$copa] = ($ptsPremios[$copa] ?? 0) + PONTOS_NBA_CUP;
    }

    $out = [];
    foreach ($posicoes as $tid => $pos) {
        $tid = (int)$tid;
        $et  = $etapas[$tid] ?? null;
        $out[$tid] = [
            'pos'         => (int)$pos,
            'regular'     => pontosPorPosicao((int)$pos),
            'etapa'       => $et,
            'playoff'     => $et ? pontosDePlayoff($et) : 0,
            'premios'     => $premios[$tid] ?? 0,
            'pts_premios' => $ptsPremios[$tid] ?? 0,
        ];
    }
    return $out;
}

/**
 * A temporada está no meio: regular salva e pontuação final ainda não.
 * Qualquer sinal de registro final (playoff gravado ou pontos travados)
 * encerra a conta ao vivo — dali em diante quem manda é o registro.
 */
function pontosParciaisEmAndamento(PDO $pdo, int $seasonId): bool
{
    try {
        $st = $pdo->prepare("SELECT 1 FROM season_registro_rascunho WHERE season_id = ? AND etapa = 'playoffs'");
        $st->execute([$seasonId]);
        if (!$st->fetchColumn()) return false;

        $st = $pdo->prepare('SELECT 1 FROM playoff_results WHERE season_id = ? LIMIT 1');
        $st->execute([$seasonId]);
        if ($st->fetchColumn()) return false;
    } catch (Throwable $e) {
        return false;   // sem rascunho não há temporada em andamento
    }
    try {
        $st = $pdo->prepare('SELECT 1 FROM season_points_lock WHERE season_id = ? LIMIT 1');
        $st->execute([$seasonId]);
        if ($st->fetchColumn()) return false;
    } catch (Throwable $e) { /* tabela nasce no primeiro registro final */ }
    return true;
}

/** Uma gravação de pontos por vez na temporada: duas juntas leriam o mesmo "antes" e somariam a diferença em dobro. */
function pontosTrancar(PDO $pdo, int $seasonId): bool
{
    $st = $pdo->prepare('SELECT GET_LOCK(?, 15)');
    $st->execute(['fba_pontos_' . $seasonId]);
    return (int)$st->fetchColumn() === 1;
}

function pontosDestrancar(PDO $pdo, int $seasonId): void
{
    try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute(['fba_pontos_' . $seasonId]); } catch (Throwable $e) {}
}

/**
 * Refaz os pontos da temporada em andamento a partir do que está SALVO
 * (classificação + rascunho) e leva pro ranking. Precisa do
 * syncTeamSeasonPoints() de api/seasons.php.
 *
 * @return bool se atualizou
 */
function pontosParciaisLancar(PDO $pdo, int $seasonId): bool
{
    if ($pdo->inTransaction() || !pontosTrancar($pdo, $seasonId)) return false;
    try {
        if (!pontosParciaisEmAndamento($pdo, $seasonId)) return false;

        $st = $pdo->prepare("SELECT s.league, s.season_number, COALESCE(sp.sprint_number, 1) AS sprint_number
                               FROM seasons s LEFT JOIN sprints sp ON sp.id = s.sprint_id WHERE s.id = ?");
        $st->execute([$seasonId]);
        $temp = $st->fetch(PDO::FETCH_ASSOC);
        $st = $pdo->prepare('SELECT dados FROM season_registro_rascunho WHERE season_id = ?');
        $st->execute([$seasonId]);
        $dados = json_decode((string)$st->fetchColumn(), true);
        // Rascunho sem formulário não é "nenhum prêmio": é não saber.
        if (!$temp || empty($dados['form']) || !is_array($dados['form'])) return false;

        $st = $pdo->prepare('SELECT team_id, position FROM season_standings WHERE season_id = ?');
        $st->execute([$seasonId]);
        $posicoes = array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
        if (!$posicoes) return false;

        $liga   = (string)$temp['league'];
        $contas = pontosParciaisCalcular($liga, $posicoes, $dados['form'],
                                         is_array($dados['bracket'] ?? null) ? $dados['bracket'] : null);

        $pdo->beginTransaction();
        // A chave única (team_id, season_id) faz disto uma troca, nunca uma segunda linha.
        $up = $pdo->prepare("INSERT INTO team_ranking_points
                (team_id, season_id, league, regular_season_position, regular_season_points,
                 playoff_champion, playoff_runner_up, playoff_conference_finals, playoff_second_round, playoff_first_round,
                 playoff_points, awards_count, awards_points)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE league = VALUES(league),
                regular_season_position = VALUES(regular_season_position), regular_season_points = VALUES(regular_season_points),
                playoff_champion = VALUES(playoff_champion), playoff_runner_up = VALUES(playoff_runner_up),
                playoff_conference_finals = VALUES(playoff_conference_finals), playoff_second_round = VALUES(playoff_second_round),
                playoff_first_round = VALUES(playoff_first_round), playoff_points = VALUES(playoff_points),
                awards_count = VALUES(awards_count), awards_points = VALUES(awards_points)");
        foreach ($contas as $tid => $c) {
            $up->execute([$tid, $seasonId, $liga, $c['pos'], $c['regular'],
                (int)($c['etapa'] === 'champion'), (int)($c['etapa'] === 'runner_up'), (int)($c['etapa'] === 'conference_final'),
                (int)($c['etapa'] === 'second_round'), (int)($c['etapa'] === 'first_round'),
                $c['playoff'], $c['premios'], $c['pts_premios']]);
        }
        syncTeamSeasonPoints($pdo, $seasonId, $liga, (int)$temp['sprint_number'], (int)$temp['season_number']);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // O preenchimento já está salvo; o ranking se acerta na próxima marcação.
        error_log('[pontos_parciais] ' . $e->getMessage());
        return false;
    } finally {
        pontosDestrancar($pdo, $seasonId);
    }
}
