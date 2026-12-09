<?php
/**
 * A TRAJETÓRIA DE UM TIME, temporada a temporada.
 *
 * A página de estatísticas respondia só "quem é o maior" — 29 rankings de
 * top 5, cada um um retrato parado. Nenhum deles conta a história de um
 * time: se subiu, se caiu, se ficou no meio a vida toda. Foi isso que a
 * Agata pediu, e é o que este endpoint alimenta.
 *
 * MESMA RÉGUA DA PÁGINA: só as temporadas da edição em andamento. No fim de
 * uma edição o elenco é desmontado e as picks refeitas — o campeão de duas
 * edições atrás não tem relação com o time de hoje, e misturar as duas
 * infla campanha e títulos com dados de outro jogo.
 *
 * O total de pontos é a SOMA dos componentes, não a coluna `points`: ela
 * está zerada em toda a base, e um gráfico de pontos lido dali seria uma
 * linha reta no zero para a liga inteira.
 */
require_once __DIR__ . '/../backend/auth.php';
require_once __DIR__ . '/../backend/db.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');

$pdo  = db();
$user = getUserSession();

$league = strtoupper(trim((string)($_GET['league'] ?? '')));
if (!in_array($league, ['ELITE', 'NEXT', 'RISE', 'ROOKIE'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Liga inválida']);
    exit;
}
$teamId = (int)($_GET['team_id'] ?? 0);
/* O segundo time existe pra comparar duas trajetorias nos mesmos eixos.
   Duas telas lado a lado nao servem: escalas diferentes fazem a mesma
   queda parecer maior num lado do que no outro. */
$teamId2 = (int)($_GET['team_id2'] ?? 0);
if ($teamId2 === $teamId) $teamId2 = 0;

try {
    /* As temporadas da edição em andamento, em ordem. Uma liga sem sprint
       ativa cairia aqui sem nenhuma temporada: nesse caso vale a edição
       mais recente, senão a tela fica vazia sem explicar por quê. */
    $st = $pdo->prepare("SELECT s.id, s.season_number
                           FROM seasons s
                          WHERE s.league = ?
                            AND s.sprint_id IN (SELECT id FROM sprints WHERE status = 'active' AND league = ?)
                       ORDER BY s.season_number ASC");
    $st->execute([$league, $league]);
    $temporadas = $st->fetchAll(PDO::FETCH_ASSOC);

    if (!$temporadas) {
        $st = $pdo->prepare("SELECT s.id, s.season_number FROM seasons s
                              WHERE s.league = ? AND s.sprint_id = (
                                    SELECT MAX(sprint_id) FROM seasons WHERE league = ?)
                           ORDER BY s.season_number ASC");
        $st->execute([$league, $league]);
        $temporadas = $st->fetchAll(PDO::FETCH_ASSOC);
    }

    $ids = array_map(fn($r) => (int)$r['id'], $temporadas);
    if (!$ids) {
        echo json_encode(['success' => true, 'league' => $league, 'temporadas' => [],
                          'times' => [], 'serie' => [], 'liga' => []]);
        exit;
    }
    $in = implode(',', $ids);

    // Os times da liga, pro seletor. Escudo junto: time na tela tem escudo.
    $st = $pdo->prepare('SELECT id, city, name, photo_url FROM teams WHERE league = ? ORDER BY name ASC');
    $st->execute([$league]);
    $times = array_map(fn($t) => [
        'id'   => (int)$t['id'],
        'nome' => trim(($t['city'] ?? '') . ' ' . ($t['name'] ?? '')),
        'curto'=> (string)$t['name'],
        'logo' => $t['photo_url'] ?: '/img/default-team.png',
    ], $st->fetchAll(PDO::FETCH_ASSOC));

    /* O retrato de cada time em cada temporada, de uma vez. Uma consulta por
       time daria 30 idas ao banco pra montar um gráfico só. */
    $sql = "SELECT s.season_number, ss.team_id, ss.position, ss.overall_position, ss.conference,
                   COALESCE(trp.regular_season_points, 0) AS p_regular,
                   COALESCE(trp.playoff_points, 0)        AS p_playoff,
                   COALESCE(trp.awards_points, 0)         AS p_premios,
                   COALESCE(trp.playoff_champion, 0)          AS campeao,
                   COALESCE(trp.playoff_runner_up, 0)         AS vice,
                   COALESCE(trp.playoff_conference_finals, 0) AS final_conf,
                   COALESCE(trp.playoff_second_round, 0)      AS segunda,
                   COALESCE(trp.playoff_first_round, 0)       AS primeira
              FROM seasons s
              JOIN season_standings ss ON ss.season_id = s.id
         LEFT JOIN team_ranking_points trp ON trp.season_id = s.id AND trp.team_id = ss.team_id
             WHERE s.id IN ($in)
          ORDER BY s.season_number ASC, ss.overall_position ASC, ss.position ASC";
    $linhas = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    /* Até onde o time chegou. A ordem importa: um campeão também tem o
       first_round marcado, então quem vence é o estágio mais alto. */
    $estagioDe = function (array $r): array {
        if ((int)$r['campeao'])    return ['campeao',    'Campeão',              6];
        if ((int)$r['vice'])       return ['vice',       'Vice',                 5];
        if ((int)$r['final_conf']) return ['final_conf', 'Final de conferência', 4];
        if ((int)$r['segunda'])    return ['segunda',    'Semifinal',            3];
        if ((int)$r['primeira'])   return ['primeira',   'Primeira rodada',      2];
        return ['fora', 'Fora dos playoffs', 1];
    };

    $porTemporada = [];   // quantos times tinha a liga em cada temporada
    foreach ($linhas as $r) {
        $n = (int)$r['season_number'];
        $porTemporada[$n] = ($porTemporada[$n] ?? 0) + 1;
    }

    $serie  = [];    // a trajetória do time pedido
    $serie2 = [];    // a do time comparado, quando há
    $liga  = [];     // a nuvem da liga: todo mundo, pro time ter contra o que se medir
    foreach ($linhas as $r) {
        [$est, $estLabel, $estN] = $estagioDe($r);
        $n     = (int)$r['season_number'];
        $total = (int)$r['p_regular'] + (int)$r['p_playoff'] + (int)$r['p_premios'];
        /* A posição geral só passou a ser gravada da 6ª temporada em diante.
           Onde falta, vale a da conferência — dizer "não tem" num gráfico de
           trajetória abriria um buraco no meio da linha de quem jogou. */
        $geral = $r['overall_position'] !== null ? (int)$r['overall_position'] : null;

        $item = [
            'temporada'   => $n,
            'team_id'     => (int)$r['team_id'],
            'posicao'     => (int)$r['position'],
            'geral'       => $geral,
            'conferencia' => $r['conference'] ?: '',
            'times_na_liga' => $porTemporada[$n] ?? 0,
            'p_regular'   => (int)$r['p_regular'],
            'p_playoff'   => (int)$r['p_playoff'],
            'p_premios'   => (int)$r['p_premios'],
            'pontos'      => $total,
            'estagio'     => $est,
            'estagio_label' => $estLabel,
            'estagio_n'   => $estN,
        ];
        $liga[] = $item;
        if ($teamId  && (int)$r['team_id'] === $teamId)  $serie[]  = $item;
        if ($teamId2 && (int)$r['team_id'] === $teamId2) $serie2[] = $item;
    }

    /* A média da liga por temporada: é a régua contra a qual a linha do time
       ganha sentido. 4 pontos numa temporada fraca é outra coisa que 4
       pontos numa temporada em que todo mundo fez 6. */
    $media = [];
    $soma = $cont = [];
    foreach ($liga as $i) {
        $n = $i['temporada'];
        $soma[$n] = ($soma[$n] ?? 0) + $i['pontos'];
        $cont[$n] = ($cont[$n] ?? 0) + 1;
    }
    foreach ($soma as $n => $s) {
        $media[] = ['temporada' => (int)$n, 'media' => $cont[$n] ? round($s / $cont[$n], 2) : 0];
    }

    /* A FORÇA DO ELENCO, temporada a temporada.
       A posição final diz como terminou; isto diz com o que jogou. Os dois
       juntos contam quando um elenco forte rendeu menos do que devia — e
       separar as duas perguntas é o ponto de ter os dois gráficos.
       O filtro é por season_id (não por season_number do próprio log), que
       é o que amarra a temporada à edição em andamento. */
    $ovr = [];
    try {
        $stO = $pdo->query("SELECT s.season_number, l.team_id,
                                   ROUND(AVG(l.ovr), 1) AS media,
                                   MAX(l.ovr) AS teto,
                                   COUNT(*) AS jogadores
                              FROM player_season_log l
                              JOIN seasons s ON s.id = l.season_id
                             WHERE s.id IN ($in) AND l.ovr IS NOT NULL AND l.team_id IS NOT NULL
                          GROUP BY s.season_number, l.team_id");
        foreach ($stO->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ovr[] = [
                'temporada' => (int)$r['season_number'],
                'team_id'   => (int)$r['team_id'],
                'media'     => (float)$r['media'],
                'teto'      => (int)$r['teto'],
                'jogadores' => (int)$r['jogadores'],
            ];
        }
    } catch (Throwable $e) {
        error_log('[stats-historico] ovr: ' . $e->getMessage());
    }

    echo json_encode([
        'success'    => true,
        'league'     => $league,
        'temporadas' => array_map(fn($t) => (int)$t['season_number'], $temporadas),
        'times'      => $times,
        'team_id'    => $teamId,
        'serie'      => $serie,
        'serie2'     => $serie2,
        'team_id2'   => $teamId2,
        'ovr'        => $ovr,
        'liga'       => $liga,
        'media_liga' => $media,
    ]);
} catch (Throwable $e) {
    error_log('[stats-historico] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Erro ao montar o histórico']);
}
