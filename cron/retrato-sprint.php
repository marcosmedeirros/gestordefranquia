<?php
/**
 * O RETRATO DE CADA SPRINT (pedido do Marcos, 04/12/2026).
 *
 * Agendar na Hostinger UMA entrada, uma vez por dia:
 *
 *   50 23 * * *  /opt/alt/php83/usr/bin/php <caminho>/cron/retrato-sprint.php
 *
 * "Sempre deixar dados salvos de sprints: times daquela sprint, rankings,
 * prêmios, campeões — tudo o que for possível salvar é bom." Prêmio e campeão
 * já ficam salvos por temporada (season_history, season_awards). O que se
 * perdia era o RETRATO do sprint: quem estava na liga, com que nome, com qual
 * GM, e o ranking — teams.user_id e teams.league são de hoje, não da época.
 *
 * Este cron mantém sprint_retratos (tabela NOVA, regra da casa): uma linha
 * por time em cada sprint, com nome, GM, pontos, temporadas e posição.
 *
 * COMO CONGELA: o cron refaz todo dia o retrato dos sprints ATIVOS com os
 * dados de hoje. Quando o sprint vira 'completed', ele para de tocar nele —
 * a última foto fica, com o GM que estava lá no fim. Sprint que já nasceu
 * fechado (os de antes de 04/12) entra uma única vez pelo --todos, com o
 * nome da época (team_season_points.team_name) e GM em branco: o dono
 * daquela época não está registrado em lugar nenhum, e dado que não existe
 * não se inventa.
 *
 * Rodadas:
 *   php cron/retrato-sprint.php           → refaz os sprints ativos (o dia a dia)
 *   php cron/retrato-sprint.php --todos   → também insere os fechados que
 *                                           ainda não têm retrato (backfill;
 *                                           retrato existente não é tocado)
 */

require_once __DIR__ . '/../backend/db.php';

$pdo = db();
$todos = in_array('--todos', $argv ?? [], true);

/** Monta e grava o retrato de UM sprint. Devolve quantas linhas gravou. */
function retratoSprint(PDO $pdo, array $sprint): int
{
    $sid   = (int)$sprint['id'];
    $ativo = $sprint['status'] === 'active';

    if (!$ativo) {
        // Fechado: se já tem retrato, está congelado — não se toca.
        $st = $pdo->prepare("SELECT COUNT(*) FROM sprint_retratos WHERE sprint_id = ?");
        $st->execute([$sid]);
        if ((int)$st->fetchColumn() > 0) return 0;
    }

    // Quem pontuou no sprint, com o nome que o time tinha na época.
    $st = $pdo->prepare("
        SELECT tsp.team_id,
               SUBSTRING_INDEX(GROUP_CONCAT(tsp.team_name ORDER BY s.season_number DESC SEPARATOR '\n'), '\n', 1) AS nome_epoca,
               SUM(tsp.points) AS pontos,
               COUNT(*) AS temporadas
          FROM team_season_points tsp
          JOIN seasons s ON s.id = tsp.season_id
         WHERE s.sprint_id = ?
      GROUP BY tsp.team_id");
    $st->execute([$sid]);

    $linhas = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $linhas[(int)$r['team_id']] = [
            'time'       => $r['nome_epoca'],
            'pontos'     => (int)$r['pontos'],
            'temporadas' => (int)$r['temporadas'],
            'user_id'    => null,
            'gm'         => null,
        ];
    }

    if ($ativo) {
        // Sprint vivo: nome e GM são os de agora (é a verdade de hoje; quando
        // o sprint fechar, esta é a foto que congela). Entram também os times
        // que estão na liga e ainda não pontuaram — time do sprint é time do
        // sprint, com 0 ponto que seja.
        $st = $pdo->prepare("
            SELECT t.id, TRIM(CONCAT(t.city, ' ', t.name)) AS time, t.user_id, u.name AS gm
              FROM teams t LEFT JOIN users u ON u.id = t.user_id
             WHERE t.league = ?");
        $st->execute([$sprint['league']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $tid = (int)$t['id'];
            if (!isset($linhas[$tid])) {
                $linhas[$tid] = ['time' => $t['time'], 'pontos' => 0, 'temporadas' => 0,
                                 'user_id' => null, 'gm' => null];
            }
            $linhas[$tid]['time']    = $t['time'];
            $linhas[$tid]['user_id'] = $t['user_id'] !== null ? (int)$t['user_id'] : null;
            $linhas[$tid]['gm']      = $t['gm'];
        }
    }

    if (!$linhas) return 0;

    // O ranking: empate divide a posição, como numa classificação de verdade.
    uasort($linhas, fn($a, $b) => $b['pontos'] <=> $a['pontos']);
    $pos = 0; $vistos = 0; $anterior = null;
    foreach ($linhas as &$l) {
        $vistos++;
        if ($l['pontos'] !== $anterior) { $pos = $vistos; $anterior = $l['pontos']; }
        $l['posicao'] = $pos;
    }
    unset($l);

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM sprint_retratos WHERE sprint_id = ?")->execute([$sid]);
        $ins = $pdo->prepare("
            INSERT INTO sprint_retratos
                   (sprint_id, league, sprint_number, team_id, time, user_id, gm, pontos, temporadas, posicao)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($linhas as $tid => $l) {
            $ins->execute([$sid, $sprint['league'], (int)$sprint['sprint_number'], $tid,
                           $l['time'], $l['user_id'], $l['gm'],
                           $l['pontos'], $l['temporadas'], $l['posicao']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return count($linhas);
}

$st = $pdo->query("SELECT id, league, sprint_number, status FROM sprints ORDER BY id");
$total = 0;
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $sprint) {
    if ($sprint['status'] !== 'active' && !$todos) continue;
    try {
        $n = retratoSprint($pdo, $sprint);
        $total += $n;
        echo sprintf("sprint %d (%s S%d, %s): %s\n",
            $sprint['id'], $sprint['league'], $sprint['sprint_number'], $sprint['status'],
            $n ? "$n times no retrato" : 'congelado, não mexi');
    } catch (Throwable $e) {
        error_log('[retrato-sprint] sprint ' . $sprint['id'] . ': ' . $e->getMessage());
        echo "sprint {$sprint['id']}: ERRO — {$e->getMessage()}\n";
    }
}
echo "— $total linhas gravadas.\n";
