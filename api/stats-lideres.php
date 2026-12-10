<?php
/**
 * OS LÍDERES DE UMA TEMPORADA — quem foi o cestinha, o reboteiro, o garçom.
 *
 * A liga sabia disso o tempo todo: 17 mil linhas de médias por temporada em
 * `player_season_stats`. O que faltava era a pergunta ficar à mão — até
 * aqui, ver o cestinha da temporada 12 era abrir a busca e saber pedir.
 *
 * MÍNIMO DE JOGOS: uma média de 40 pontos em duas partidas não é liderança,
 * é amostra. O corte é o mesmo da busca, pra duas telas não darem dois
 * cestinhas diferentes para a mesma temporada.
 *
 * A FOTO: só 294 dos 1343 jogadores têm `foto_adicional`. Quem não tem cai
 * no escudo do time — um retrato vazio num card de destaque fica pior do
 * que o escudo de quem ele defendeu.
 */
require_once __DIR__ . '/../backend/auth.php';
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/stats_catalogo.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');

$pdo = db();

$league = strtoupper(trim((string)($_GET['league'] ?? '')));
if (!in_array($league, ['ELITE', 'NEXT', 'RISE', 'ROOKIE'], true)) $league = 'ELITE';
$temporada = isset($_GET['temporada']) ? (int)$_GET['temporada'] : 0;

try {
    /* Sem temporada pedida, a última que tem estatística — e não a última
       que existe: uma temporada recém-criada ainda não tem número nenhum, e
       a tela abriria vazia em todo começo de temporada. */
    /* SÓ A EDIÇÃO EM ANDAMENTO: o season_number recomeça a cada edição, e
       a tabela guarda a liga inteira. Sem o recorte, a lista de temporadas
       mistura edições e a 5 de uma aparece junto da 5 da outra. */
    $edicao = statsEdicaoAtivaSql($league);

    if ($temporada <= 0) {
        $st = $pdo->prepare("SELECT MAX(season_number) FROM player_season_stats
                              WHERE league = ? AND games > 0 AND season_id IN $edicao");
        $st->execute([$league]);
        $temporada = (int)($st->fetchColumn() ?: 0);
    }

    $st = $pdo->prepare("SELECT DISTINCT season_number FROM player_season_stats
                          WHERE league = ? AND games > 0 AND season_id IN $edicao
                       ORDER BY season_number DESC");
    $st->execute([$league]);
    $temporadas = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

    if (!$temporada) {
        echo json_encode(['success' => true, 'league' => $league, 'temporada' => 0,
                          'temporadas' => [], 'lideres' => []]);
        exit;
    }

    $lideres = [];
    foreach (statsMetricasJogador() as $chave => $meta) {
        if (in_array($chave, ['jogos', 'min'], true)) continue;   // não são disputa, são contexto
        $col = $meta['coluna'];                                   // do catálogo, nunca de input

        $st = $pdo->prepare("SELECT p.name AS nome, p.foto_adicional, s.$col AS valor, s.games,
                                    t.photo_url, TRIM(CONCAT(COALESCE(t.city,''),' ',t.name)) AS time
                               FROM player_season_stats s
                               JOIN players p ON p.id = s.player_id
                          LEFT JOIN teams t ON t.id = s.team_id
                              WHERE s.league = :lg AND s.season_number = :t
                                AND s.season_id IN $edicao
                                AND s.games >= :min AND s.$col IS NOT NULL
                           ORDER BY s.$col DESC, s.games DESC, p.name ASC
                              LIMIT 3");
        $st->execute([':lg' => $league, ':t' => $temporada, ':min' => STATS_MIN_JOGOS]);
        $top = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$top) continue;

        $lideres[] = [
            'chave'  => $chave,
            'label'  => $meta['label'],
            'curto'  => $meta['curto'],
            'podio'  => array_map(fn($r) => [
                'nome'  => $r['nome'],
                'foto'  => $r['foto_adicional'] ?: null,
                'logo'  => $r['photo_url'] ?: '/img/default-team.png',
                'time'  => $r['time'],
                'valor' => (float)$r['valor'],
                'jogos' => (int)$r['games'],
            ], $top),
        ];
    }

    /* POR QUE ESTÁ VAZIO — a tela não pode chutar.
       A ROOKIE guarda a estatística mas perde o jogador: na virada de edição
       os elencos dela somem de players, e o pódio precisa do nome, que só
       existe lá. Dizer "ainda não tem estatística lançada" seria mentira:
       a estatística está lá, o jogador é que não está mais. */
    $motivo = null;
    if (!$lideres) {
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM player_season_stats s
                                  WHERE s.league = ? AND s.season_number = ?
                                    AND s.season_id IN $edicao AND s.games >= ?");
            $st->execute([$league, $temporada, STATS_MIN_JOGOS]);
            $motivo = ((int)$st->fetchColumn() > 0) ? 'sem_jogador' : 'sem_stats';
        } catch (Throwable $e) {
            error_log('[stats-lideres] motivo: ' . $e->getMessage());
        }
    }

    echo json_encode([
        'success'    => true,
        'league'     => $league,
        'temporada'  => $temporada,
        'motivo'     => $motivo,
        'temporadas' => $temporadas,
        'min_jogos'  => STATS_MIN_JOGOS,
        'lideres'    => $lideres,
    ]);
} catch (Throwable $e) {
    error_log('[stats-lideres] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Erro ao buscar os líderes']);
}
