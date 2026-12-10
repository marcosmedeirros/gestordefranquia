<?php
/**
 * A BUSCA DE ESTATÍSTICAS — perguntar com as próprias palavras.
 *
 * A página respondia 29 perguntas fixas. Quem queria "mais rebotes na
 * temporada 5" não tinha onde perguntar: o dado estava no banco e não havia
 * caminho até ele. Aqui a frase vira consulta.
 *
 * O texto do usuário NUNCA entra no SQL. Ele é lido para escolher uma
 * entrada do catálogo e alguns números (temporada, posição, quantos); a
 * consulta em si é montada de constantes do código. A diferença entre uma
 * busca e uma injeção não pode depender de uma função de escape.
 *
 * @see backend/stats_catalogo.php  o que dá pra perguntar
 */
require_once __DIR__ . '/../backend/auth.php';
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/stats_catalogo.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');

$pdo = db();

$qBruto = (string)($_GET['q'] ?? '');
$league = strtoupper(trim((string)($_GET['league'] ?? '')));
if (!in_array($league, ['ELITE', 'NEXT', 'RISE', 'ROOKIE'], true)) $league = 'ELITE';

/* A LISTA DO QUE DÁ PRA PERGUNTAR.
   Digitar só funciona pra quem já sabe o que pode pedir; quem abre a
   página pela primeira vez não tem como saber que existe "tocos" e não
   existe "duplo-duplo". A tela monta o dropdown a partir daqui. */
if (isset($_GET['opcoes'])) {
    $temporadas = [];
    try {
        $edicao = statsEdicaoAtivaSql($league);
        $st = $pdo->prepare("SELECT DISTINCT season_number FROM player_season_stats
                              WHERE league = ? AND games > 0 AND season_id IN $edicao
                           ORDER BY season_number DESC");
        $st->execute([$league]);
        $temporadas = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        error_log('[stats-busca] opcoes: ' . $e->getMessage());
    }
    /* Quantos times a liga tem hoje: é o teto do "terminou em Nº". Oferecer
       32 posições numa liga de 16 seria prometer resposta que não existe. */
    $maxPos = 0;
    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM teams WHERE league = ?');
        $st->execute([$league]);
        $maxPos = (int)$st->fetchColumn();
    } catch (Throwable $e) { $maxPos = 0; }

    echo json_encode(['success' => true, 'league' => $league, 'opcoes' => statsOpcoes(),
                      'temporadas' => $temporadas, 'max_posicao' => $maxPos ?: 16]);
    exit;
}

/* A ESCOLHA DIRETA, vinda do dropdown. Vale mais que o texto: aqui não há
   o que interpretar, e uma opção escolhida na lista nunca deve cair no
   "não entendi" por uma palavra que o parser não conhece. */
$op = trim((string)($_GET['op'] ?? ''));

$q = statsNormalizar($qBruto);
if ($op === '' && $q === '') {
    echo json_encode(['success' => true, 'entendi' => false, 'sugestoes' => statsSugestoes()]);
    exit;
}

/* ─── Ler a frase ──────────────────────────────────────────────────── */

// A liga pode vir na própria pergunta e manda na aba.
foreach (['ELITE', 'NEXT', 'RISE', 'ROOKIE'] as $lg) {
    if (preg_match('/\b' . strtolower($lg) . '\b/', $q)) { $league = $lg; break; }
}

/* A temporada: "temporada 5", "t5", "na 5a". Só vale como temporada quando
   vem colada a uma dessas palavras — senão o 6 de "mais em 6º" viraria
   filtro de temporada e a pergunta mudaria de assunto. */
$temporada = null;
if (preg_match('/\b(?:temporada|season|temp)\s*(\d{1,2})\b/', $q, $m)) $temporada = (int)$m[1];
elseif (preg_match('/\bt(\d{1,2})\b/', $q, $m))                        $temporada = (int)$m[1];

// A posição, pra perguntas de time: "ficou mais em 1", "mais em 6o".
$posicao = null;
if (preg_match('/\b(?:em|na|no|posicao|lugar|colocacao)\s*(\d{1,2})\s*(?:o|a|º|ª)?\b/', $q, $m)) $posicao = (int)$m[1];

// Menor ou maior.
$asc = (bool)preg_match('/\b(menor|menores|pior|piores|menos|ultimo|ultimos)\b/', $q);

// Quantos. "top 10", "os 3 maiores".
$limite = 5;
if (preg_match('/\btop\s*(\d{1,2})\b/', $q, $m)) $limite = (int)$m[1];
elseif (preg_match('/\b(\d{1,2})\s*(?:maiores|melhores|primeiros)\b/', $q, $m)) $limite = (int)$m[1];
$limite = max(3, min(25, $limite));

// De time ou de jogador?
$ehTime = false;
foreach (statsPalavrasDeTime() as $p) {
    if (preg_match('/\b' . preg_quote($p, '/') . '\b/', $q)) { $ehTime = true; break; }
}
if ($posicao !== null && preg_match('/\b(ficou|terminou|acabou|mais vezes|vezes)\b/', $q)) $ehTime = true;

$minJogos = STATS_MIN_JOGOS;
if (preg_match('/\bsem\s+minimo\b/', $q)) $minJogos = 1;

/* O dropdown manda: se veio uma opção escolhida, ela define tudo e o que
   foi lido do texto acima é descartado. */
$metricaForcada = null;
$ehOvr = (bool)preg_match('/\b(ovr|overall|geral|melhor jogador|melhores jogadores)\b/', $q);
if ($op !== '') {
    $ehTime = str_starts_with($op, 'time_');
    $ehOvr  = ($op === 'jog_ovr');
    if (!$ehTime && !$ehOvr && str_starts_with($op, 'jog_')) {
        $cand = substr($op, 4);
        if (isset(statsMetricasJogador()[$cand])) $metricaForcada = $cand;
    }
    $asc = isset($_GET['ordem']) && $_GET['ordem'] === 'asc';
    if (isset($_GET['temporada'])) {
        $t = (int)$_GET['temporada'];
        $temporada = $t > 0 ? $t : null;
    }
    if (isset($_GET['pos'])) {
        $p = (int)$_GET['pos'];
        $posicao = $p > 0 ? $p : null;
    }
    if ($ehTime && $op !== 'time_posicao') $posicao = null;
    if ($op === 'time_posicao' && $posicao === null) $posicao = 1;
}

$resposta = ['success' => true, 'entendi' => false, 'pergunta' => $qBruto,
             'league' => $league, 'sugestoes' => statsSugestoes()];

try {
    /* ─── Perguntas de TIME ────────────────────────────────────────── */
    if ($ehTime || $posicao !== null) {
        $tipo = null;
        if ($op !== '') {
            // Veio da lista: nada a adivinhar.
            $tipo = $op === 'time_posicao' ? 'vezes_posicao' : substr($op, 5);
        } else {
            foreach (statsPerguntasDeTime() as $chave => $meta) {
                foreach ($meta['palavras'] as $p) {
                    if (str_contains($q, statsNormalizar($p))) { $tipo = $chave; break 2; }
                }
            }
            if ($posicao !== null) $tipo = 'vezes_posicao';
            if ($tipo === null)    $tipo = 'titulos';
        }

        /* Mesma régua do resto da página: a edição em andamento. Misturar
           edições soma o campeão de um jogo que já foi desmontado. */
        $temps = "(SELECT id FROM seasons WHERE league = :lg AND sprint_id IN
                   (SELECT id FROM sprints WHERE status = 'active' AND league = :lg2))";

        if ($tipo === 'vezes_posicao') {
            $pos = $posicao ?: 1;
            $sql = "SELECT t.id, TRIM(CONCAT(COALESCE(t.city,''),' ',t.name)) AS nome, t.photo_url,
                           COUNT(*) AS valor
                      FROM season_standings ss
                      JOIN teams t ON t.id = ss.team_id
                     WHERE ss.season_id IN $temps AND ss.position = :pos
                  GROUP BY t.id
                  ORDER BY valor DESC, nome ASC
                     LIMIT $limite";
            $st = $pdo->prepare($sql);
            $st->execute([':lg' => $league, ':lg2' => $league, ':pos' => $pos]);
            $resposta['titulo']    = "Quem mais terminou em {$pos}º";
            $resposta['subtitulo'] = "{$league} · posição na conferência · edição atual";
            $resposta['unidade']   = 'vezes';
        } else {
            $campo = [
                'titulos'     => 'SUM(trp.playoff_champion)',
                'vices'       => 'SUM(trp.playoff_runner_up)',
                'playoffs'    => 'SUM(trp.playoff_first_round + trp.playoff_second_round + trp.playoff_conference_finals + trp.playoff_runner_up + trp.playoff_champion > 0)',
                'pontos_liga' => 'SUM(COALESCE(trp.regular_season_points,0) + COALESCE(trp.playoff_points,0) + COALESCE(trp.awards_points,0))',
            ][$tipo];
            $ordem = $asc ? 'ASC' : 'DESC';
            $sql = "SELECT t.id, TRIM(CONCAT(COALESCE(t.city,''),' ',t.name)) AS nome, t.photo_url,
                           $campo AS valor
                      FROM team_ranking_points trp
                      JOIN teams t ON t.id = trp.team_id
                     WHERE trp.season_id IN $temps
                  GROUP BY t.id
                    HAVING valor > 0
                  ORDER BY valor $ordem, nome ASC
                     LIMIT $limite";
            $st = $pdo->prepare($sql);
            $st->execute([':lg' => $league, ':lg2' => $league]);
            $rotulos = ['titulos' => 'Mais títulos', 'vices' => 'Mais vices',
                        'playoffs' => 'Mais idas ao playoff', 'pontos_liga' => 'Mais pontos no ranking'];
            $resposta['titulo']    = $rotulos[$tipo];
            $resposta['subtitulo'] = "{$league} · edição atual";
            $resposta['unidade']   = $tipo === 'pontos_liga' ? 'pts' : 'vezes';
        }

        $linhas = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $linhas[] = [
                'nome'  => $r['nome'],
                'logo'  => $r['photo_url'] ?: '/img/default-team.png',
                'valor' => (float)$r['valor'],
                'extra' => '',
            ];
        }
        $resposta['entendi'] = true;
        $resposta['tipo']    = 'time';
        $resposta['linhas']  = $linhas;
        echo json_encode($resposta);
        exit;
    }

    /* ─── OVR, que mora no log histórico ───────────────────────────── */
    if ($ehOvr) {
        $ordem = $asc ? 'ASC' : 'DESC';
        $filtroT = $temporada !== null ? 'AND l.season_number = :t' : '';
        /* SÓ A EDIÇÃO EM ANDAMENTO. O log guarda a liga inteira desde o
           começo, e o season_number recomeça a cada edição: sem este
           recorte, "maiores OVR" somava elencos de um jogo que já foi
           desmontado — 4.675 linhas só na ELITE. */
        $edicao = statsEdicaoAtivaSql($league);
        $sql = "SELECT l.player_name AS nome, l.ovr AS valor, l.season_number, l.age,
                       t.photo_url, TRIM(CONCAT(COALESCE(t.city,''),' ',t.name)) AS time
                  FROM player_season_log l
             LEFT JOIN teams t ON t.id = l.team_id
                 WHERE l.league = :lg AND l.ovr IS NOT NULL AND l.season_id IN $edicao $filtroT
              ORDER BY l.ovr $ordem, l.player_name ASC
                 LIMIT $limite";
        $st = $pdo->prepare($sql);
        $par = [':lg' => $league];
        if ($temporada !== null) $par[':t'] = $temporada;
        $st->execute($par);

        $linhas = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $linhas[] = [
                'nome'  => $r['nome'],
                'logo'  => $r['photo_url'] ?: '/img/default-team.png',
                'valor' => (float)$r['valor'],
                'extra' => trim(($r['time'] ?? '') . ' · T' . $r['season_number'] . ($r['age'] ? ' · ' . $r['age'] . ' anos' : '')),
            ];
        }
        $resposta['entendi']   = true;
        $resposta['tipo']      = 'jogador';
        $resposta['titulo']    = $asc ? 'Menores OVR' : 'Maiores OVR';
        $resposta['subtitulo'] = "{$league}" . ($temporada !== null ? " · temporada {$temporada}" : ' · todas as temporadas') . ' · edição atual';
        $resposta['unidade']   = 'OVR';
        $resposta['linhas']    = $linhas;
        echo json_encode($resposta);
        exit;
    }

    /* ─── Perguntas de JOGADOR ─────────────────────────────────────── */
    $metricas = statsMetricasJogador();
    $achada = $metricaForcada;
    foreach ($metricas as $chave => $meta) {
        if ($achada !== null) break;
        foreach ($meta['palavras'] as $p) {
            if (preg_match('/\b' . preg_quote(statsNormalizar($p), '/') . '\b/', $q)) { $achada = $chave; break 2; }
        }
    }
    if ($achada === null) {
        $resposta['erro'] = 'Não entendi o que você quer ver. Tente uma das sugestões.';
        echo json_encode($resposta);
        exit;
    }

    $meta  = $metricas[$achada];
    $col   = $meta['coluna'];          // do catálogo, nunca do texto
    $ordem = $asc ? 'ASC' : 'DESC';
    $filtroT = $temporada !== null ? 'AND s.season_number = :t' : '';
    $edicao  = statsEdicaoAtivaSql($league);   // mesma razão do OVR acima

    $sql = "SELECT p.name AS nome, s.$col AS valor, s.season_number, s.games,
                   t.photo_url, TRIM(CONCAT(COALESCE(t.city,''),' ',t.name)) AS time
              FROM player_season_stats s
              JOIN players p ON p.id = s.player_id
         LEFT JOIN teams t ON t.id = s.team_id
             WHERE s.league = :lg AND s.season_id IN $edicao
                               AND s.games >= :min AND s.$col IS NOT NULL $filtroT
          ORDER BY s.$col $ordem, s.games DESC, p.name ASC
             LIMIT $limite";
    $st = $pdo->prepare($sql);
    $par = [':lg' => $league, ':min' => $minJogos];
    if ($temporada !== null) $par[':t'] = $temporada;
    $st->execute($par);

    $linhas = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $linhas[] = [
            'nome'  => $r['nome'],
            'logo'  => $r['photo_url'] ?: '/img/default-team.png',
            'valor' => (float)$r['valor'],
            'extra' => trim(($r['time'] ?? '') . ' · T' . $r['season_number'] . ' · ' . $r['games'] . ' jogos'),
        ];
    }

    $resposta['entendi']   = true;
    $resposta['tipo']      = 'jogador';
    $resposta['titulo']    = ($asc ? 'Menores médias de ' : 'Maiores médias de ') . mb_strtolower($meta['label']);
    $resposta['subtitulo'] = "{$league}" . ($temporada !== null ? " · temporada {$temporada}" : ' · todas as temporadas')
                           . ' · edição atual'
                           . ($minJogos > 1 ? " · mínimo de {$minJogos} jogos" : ' · sem mínimo de jogos');
    $resposta['unidade']   = $meta['curto'];
    $resposta['linhas']    = $linhas;
    echo json_encode($resposta);
} catch (Throwable $e) {
    error_log('[stats-busca] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Erro ao buscar']);
}
