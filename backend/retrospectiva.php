<?php
/**
 * RETROSPECTIVA DO ANO — os dados.
 *
 * Uma retrospectiva por GM: o ano dele na FBA, com a liga entrando só como
 * régua ("você fez X dos Y da liga"). Nada aqui escreve no jogo.
 *
 * ── POR QUE DUAS FUNÇÕES, COM CACHE SÓ NUMA ─────────────────────────────────
 *
 * retroDoUsuario() é barata: toda consulta já nasce filtrada por um GM, então
 * mesmo o LAG sobre `palpites` (66 mil linhas na liga) varre só as mil dele.
 * Roda ao vivo, e o GM vê o número de agora.
 *
 * retroDaLiga() é o contrário: soma 19 jogos da liga inteira, e o LAG ali
 * varre tudo. Isso não pode acontecer a cada abertura — fica em cache de 24h
 * numa tabela própria. O número da liga é contexto; estar algumas horas
 * atrasado não muda nada na tela, e a diferença de peso é grande.
 *
 * ── COMO O TEMPO DE JOGO É MEDIDO ───────────────────────────────────────────
 *
 * Nada aqui é estimado. Cada jogo entra por um dos quatro caminhos do catálogo
 * em JOGOS_CATALOGO, na ordem de confiança:
 *
 *   'direto'  o próprio jogo grava início e fim (Build, Caminho, Geo, Dream
 *             Team, Pokémon). É a medida boa: dá a duração da partida.
 *   'coluna'  o jogo grava a duração num campo (Memória, tempo_segundos).
 *   'lag'     o jogo só grava QUANDO a partida terminou. Aí o tempo sai do
 *             intervalo entre duas partidas seguidas DO MESMO GM, cortado em
 *             2..900s: abaixo de 2s é gravação dupla, acima de 900s a pessoa
 *             levantou da cadeira e voltou depois — contar isso como jogo
 *             inventaria hora que ninguém passou ali.
 *   'diario'  jogo de um-por-dia que só guarda a data (Termo, Bomba, Quem sou
 *             eu, Quiz). Não tem hora nenhuma, e por isso NÃO RECEBE TEMPO:
 *             aparece com partidas e tempo zero, e a tela escreve "uma por
 *             dia" no lugar do relógio. Preencher isso com média seria chute.
 *
 * O FBA Draft (draftfut_partidas) não tem coluna de usuário — a partida não
 * sabe quem jogou. Então ele existe só no total da liga, nunca no card de
 * ninguém, e é por isso que 'usuario' é null no catálogo dele.
 *
 * Em Dream Team e Pokémon PVP um duelo é de duas pessoas. No card do GM a
 * duração conta inteira pros dois (os dois jogaram aquilo mesmo); no total da
 * liga a linha é contada uma vez só, senão a liga "jogaria" o dobro.
 */

declare(strict_types=1);

const RETRO_ANO = 2026;

/** Quanto tempo o retrato da liga vale antes de ser refeito. */
const RETRO_CACHE_HORAS = 24;

/**
 * O catálogo dos jogos do menu Games.
 *
 * tabela   onde a partida mora
 * usuario  coluna do GM, ou null quando a tabela não sabe quem jogou
 * usuario2 segunda coluna de GM, nos jogos de duelo
 * tempo    'direto' | 'coluna' | 'lag' | 'diario'  (ver o cabeçalho)
 * ini/fim  só no 'direto'; fim aceita expressão SQL
 * col      só no 'coluna'
 * ts       só no 'lag': a coluna de quando a partida aconteceu
 * teto     limite de segundos que uma partida pode ter; acima disso é sujeira
 * onde     filtro extra opcional
 */
const JOGOS_CATALOGO = [
    /* APOSTAS NÃO ESTÁ AQUI, E É DE PROPÓSITO (pedido do Marcos, 04/12/2026).
       Palpite é um clique avulso, não partida: com 66 mil palpites ele
       esmagava qualquer ranking de jogo e ainda aparecia DUAS vezes — no
       ranking e no próprio cartão de apostas, que é de onde ele nunca saiu.
       Os números de aposta vêm de `palpites`/`acertos` no payload, não daqui. */
    ['nome' => 'Flappy',         'tabela' => 'flappy_historico',       'usuario' => 'id_usuario', 'tempo' => 'lag',    'ts' => 'data_jogo'],
    ['nome' => 'Build',          'tabela' => 'build_partidas',         'usuario' => 'id_usuario', 'tempo' => 'direto', 'ini' => 'created_at', 'fim' => 'concluido_em', 'teto' => 3600],
    ['nome' => 'Copero',         'tabela' => 'copero_carreiras',       'usuario' => 'id_usuario', 'tempo' => 'lag',    'ts' => 'encerrada_em', 'onde' => 'encerrada_em IS NOT NULL'],
    ['nome' => 'Memória',        'tabela' => 'memoria_historico',      'usuario' => 'id_usuario', 'tempo' => 'coluna', 'col' => 'tempo_segundos', 'teto' => 1800],
    ['nome' => 'Termo',          'tabela' => 'termo_historico',        'usuario' => 'id_usuario', 'tempo' => 'diario'],
    ['nome' => 'Bomba',          'tabela' => 'bomba_historico',        'usuario' => 'id_usuario', 'tempo' => 'diario'],
    ['nome' => 'Acerte a Cesta', 'tabela' => 'acerteacesta_historico', 'usuario' => 'id_usuario', 'tempo' => 'lag',    'ts' => 'data_jogo'],
    ['nome' => 'Quiz do dia',    'tabela' => 'quiz_votos',             'usuario' => 'id_usuario', 'tempo' => 'diario'],
    ['nome' => 'Quem sou eu',    'tabela' => 'quemsoueu_partidas',     'usuario' => 'id_usuario', 'tempo' => 'diario'],
    ['nome' => 'Termo Dueto',    'tabela' => 'termo_dueto_historico',  'usuario' => 'id_usuario', 'tempo' => 'diario'],
    ['nome' => 'Caminho',        'tabela' => 'caminho_carreiras',      'usuario' => 'id_usuario', 'tempo' => 'direto', 'ini' => 'criado_em', 'fim' => 'COALESCE(encerrado_em, atualizado_em)', 'teto' => 5400],
    ['nome' => 'Hoops',          'tabela' => 'hoops_temporadas',       'usuario' => 'id_usuario', 'tempo' => 'lag',    'ts' => 'criado_em'],
    ['nome' => 'escaleAi',       'tabela' => 'fnba_escalacoes',        'usuario' => 'user_id',    'tempo' => 'diario', 'distinto' => 'rodada_id'],
    ['nome' => 'Dream Team',     'tabela' => 'dreamteam_duelos',       'usuario' => 'id_criador', 'usuario2' => 'id_desafiado', 'tempo' => 'direto', 'ini' => 'criado_em', 'fim' => 'concluido_em', 'teto' => 3600],
    ['nome' => 'Dino',           'tabela' => 'dino_historico',         'usuario' => 'id_usuario', 'tempo' => 'lag',    'ts' => 'data_jogo'],
    ['nome' => 'FBA Geo',        'tabela' => 'geo_partidas',           'usuario' => 'user_id',    'tempo' => 'direto', 'ini' => 'criado_em', 'fim' => 'fim_em', 'teto' => 3600, 'onde' => 'teste = 0'],
    ['nome' => 'Pokémon PVP',    'tabela' => 'psd_partidas',           'usuario' => 'a_uid',      'usuario2' => 'b_uid', 'tempo' => 'direto', 'ini' => 'criado', 'fim' => 'atualizado', 'teto' => 3600],
    ['nome' => 'FBA Draft',      'tabela' => 'draftfut_partidas',      'usuario' => null,         'tempo' => 'diario'],
];

/** Garante a tabelinha do cache do retrato da liga. */
function retroGaranteCache(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS retrospectiva_cache (
        chave VARCHAR(64) NOT NULL PRIMARY KEY,
        payload MEDIUMTEXT NOT NULL,
        criado_em DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** O WHERE do GM: um jogo de duelo tem duas colunas de dono. */
function retroFiltroDono(array $j, int $uid): array
{
    if ($j['usuario'] === null) return ['0 = 1', []];
    if (!empty($j['usuario2'])) {
        return ["({$j['usuario']} = ? OR {$j['usuario2']} = ?)", [$uid, $uid]];
    }
    return ["{$j['usuario']} = ?", [$uid]];
}

/**
 * Partidas e segundos de um jogo. Com $uid, do GM; sem, da liga toda.
 * Devolve ['jogadas' => int, 'seg' => int, 'gms' => int].
 */
function retroJogo(PDO $pdo, array $j, ?int $uid): array
{
    $tab = $j['tabela'];
    $cond = [];
    $args = [];
    if (!empty($j['onde'])) $cond[] = $j['onde'];
    if ($uid !== null) {
        [$f, $a] = retroFiltroDono($j, $uid);
        $cond[] = $f;
        $args = array_merge($args, $a);
    }
    $where = $cond ? 'WHERE ' . implode(' AND ', $cond) : '';

    // Quantas partidas. O escaleAi conta rodadas escaladas, não jogador
    // escolhido: cada escalação grava uma linha por atleta, e contar linha
    // diria que quem escalou 8 jogadores "jogou 8 vezes".
    $quanto = !empty($j['distinto']) ? "COUNT(DISTINCT {$j['distinto']})" : 'COUNT(*)';
    $colDono = $j['usuario'];
    $gms = $colDono ? "COUNT(DISTINCT $colDono)" : '0';

    $st = $pdo->prepare("SELECT $quanto AS jogadas, $gms AS gms FROM $tab $where");
    $st->execute($args);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $out = ['jogadas' => (int)($r['jogadas'] ?? 0), 'seg' => 0, 'gms' => (int)($r['gms'] ?? 0)];
    if ($out['jogadas'] === 0) return $out;

    $teto = (int)($j['teto'] ?? 900);

    if ($j['tempo'] === 'direto') {
        $d = "TIMESTAMPDIFF(SECOND, {$j['ini']}, {$j['fim']})";
        $st = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN $d BETWEEN 1 AND $teto THEN $d ELSE 0 END),0) AS seg
                               FROM $tab $where");
        $st->execute($args);
        $out['seg'] = (int)$st->fetchColumn();
    } elseif ($j['tempo'] === 'coluna') {
        $c = $j['col'];
        $st = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN $c BETWEEN 1 AND $teto THEN $c ELSE 0 END),0) AS seg
                               FROM $tab $where");
        $st->execute($args);
        $out['seg'] = (int)$st->fetchColumn();
    } elseif ($j['tempo'] === 'lag') {
        // O intervalo tem que ser medido DENTRO de cada GM: entre a última
        // partida de um e a primeira do outro não existe tempo de jogo.
        $ts = $j['ts'];
        $part = $colDono ? "PARTITION BY $colDono " : '';
        $st = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN s BETWEEN 2 AND 900 THEN s ELSE 0 END),0) AS seg FROM (
                               SELECT TIMESTAMPDIFF(SECOND, LAG($ts) OVER ({$part}ORDER BY $ts), $ts) AS s
                                 FROM $tab $where) q");
        $st->execute($args);
        $out['seg'] = (int)$st->fetchColumn();
    }
    // 'diario' fica em zero de propósito — ver o cabeçalho do arquivo.

    return $out;
}

/** O menu Games de um GM, do mais jogado pro menos. */
function retroJogosDoUsuario(PDO $pdo, int $uid): array
{
    $out = [];
    foreach (JOGOS_CATALOGO as $j) {
        if ($j['usuario'] === null) continue;   // sem dono, não entra em card de ninguém
        $r = retroJogo($pdo, $j, $uid);
        if ($r['jogadas'] > 0) {
            $out[] = ['nome' => $j['nome'], 'jogadas' => $r['jogadas'], 'seg' => $r['seg'],
                      'diario' => $j['tempo'] === 'diario'];
        }
    }
    usort($out, fn($a, $b) => $b['jogadas'] <=> $a['jogadas']);
    return $out;
}

/** Os times com quem este time mais fechou troca. */
function retroParceiros(PDO $pdo, int $tid, int $limite = 5): array
{
    $sql = "WITH par AS (
              SELECT from_team_id AS a, to_team_id AS b FROM trades WHERE status='accepted'
              UNION ALL SELECT to_team_id, from_team_id FROM trades WHERE status='accepted'
            )
            SELECT CONCAT(o.city,' ',o.name) AS time, COALESCE(uo.name,'sem GM') AS gm, COUNT(*) AS n
              FROM par JOIN teams o ON o.id = par.b
              LEFT JOIN users uo ON uo.id = o.user_id
             WHERE par.a = ? AND par.b <> par.a
             GROUP BY o.id, time, gm ORDER BY n DESC, time LIMIT $limite";
    $st = $pdo->prepare($sql);
    $st->execute([$tid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** O nome de cada prêmio, pra tela não mostrar "all_def_1". */
const RETRO_PREMIOS = [
    'mvp'         => 'MVP',
    'finals_mvp'  => 'MVP das Finais',
    'dpoy'        => 'Melhor Defensor',
    'roy'         => 'Calouro do Ano',
    'mip'         => 'Mais Evoluído',
    '6th_man'     => 'Sexto Homem',
    'all_nba_1'   => 'All-NBA 1º Time',
    'all_nba_2'   => 'All-NBA 2º Time',
    'all_nba_3'   => 'All-NBA 3º Time',
    'all_def_1'   => 'All-Defensive 1º Time',
    'all_def_2'   => 'All-Defensive 2º Time',
];

/**
 * O MELHOR TIME QUE ELE TEVE — os jogadores que ganharam prêmio vestindo a
 * camisa dele, do que mais ganhou pro que menos.
 *
 * Isto existe no lugar de "a sua maior estrela", que era o maior OVR do elenco
 * de HOJE: um número que fala do mercado desta semana, não do ano. Quem passou
 * pelo time e ganhou prêmio é o que sobra de uma temporada inteira, e é isso
 * que uma retrospectiva tem que contar.
 */
function retroPremiados(PDO $pdo, int $tid, int $limite = 6): array
{
    $st = $pdo->prepare("SELECT sa.player_name AS jogador, sa.award_type AS premio
                           FROM season_awards sa
                          WHERE sa.team_id = ? AND sa.player_name IS NOT NULL AND sa.player_name <> ''
                       ORDER BY sa.id");
    $st->execute([$tid]);

    $porJogador = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $nome = $r['jogador'];
        if (!isset($porJogador[$nome])) $porJogador[$nome] = ['jogador' => $nome, 'n' => 0, 'premios' => []];
        $porJogador[$nome]['n']++;
        $rot = RETRO_PREMIOS[$r['premio']] ?? $r['premio'];
        if (!in_array($rot, $porJogador[$nome]['premios'], true)) {
            $porJogador[$nome]['premios'][] = $rot;
        }
    }
    $lista = array_values($porJogador);
    usort($lista, fn($a, $b) => $b['n'] <=> $a['n'] ?: strcmp($a['jogador'], $b['jogador']));
    return array_slice($lista, 0, $limite);
}

/** O maior pontuador por jogo que já vestiu a camisa do time. */
function retroArtilheiro(PDO $pdo, int $tid): ?array
{
    $st = $pdo->prepare("SELECT p.name AS jogador, pss.pts_pg AS pts, pss.season_number AS temp
                           FROM player_season_stats pss
                           JOIN players p ON p.id = pss.player_id
                          WHERE pss.team_id = ? AND pss.pts_pg IS NOT NULL
                       ORDER BY pss.pts_pg DESC LIMIT 1");
    $st->execute([$tid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    return ['jogador' => $r['jogador'], 'pts' => (float)$r['pts'], 'temp' => (int)$r['temp']];
}

/** Pontuação temporada a temporada, separada por edição. */
function retroPontosPorSprint(PDO $pdo, int $tid): array
{
    $st = $pdo->prepare("SELECT COALESCE(sp.sprint_number,1) AS sprint, tsp.season_number AS temp, tsp.points AS pts
                           FROM team_season_points tsp
                           LEFT JOIN seasons s ON s.id = tsp.season_id
                           LEFT JOIN sprints sp ON sp.id = s.sprint_id
                          WHERE tsp.team_id = ?
                       ORDER BY sprint, temp");
    $st->execute([$tid]);
    $series = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $series[(int)$r['sprint']][] = (int)$r['pts'];
    }
    ksort($series);
    return $series;
}

/**
 * O uso que UM GM fez do bot do WhatsApp no ano.
 *
 * O elo é o telefone: whatsapp_fila.pedido_por guarda o JID de quem pediu o
 * comando, e users.phone guarda o número. Conta antiga de WhatsApp não tem o
 * nono dígito no JID (5555997164253 vira 555597164253@...), então procura as
 * duas formas. Sem telefone no cadastro, o bloco volta zerado — e o cartão
 * simplesmente não aparece.
 */
function retroBotDoUsuario(PDO $pdo, int $uid): array
{
    $vazio = ['bot_pedidos' => 0, 'bot_favorito' => null, 'bot_favorito_n' => 0, 'bot_posicao' => 0];
    try {
        $st = $pdo->prepare("SELECT phone FROM users WHERE id = ?");
        $st->execute([$uid]);
        $num = preg_replace('/\D/', '', (string)$st->fetchColumn());
        if ($num === '') return $vazio;

        $jids = [$num . '@s.whatsapp.net'];
        if (strlen($num) === 13 && $num[4] === '9') {
            $jids[] = substr($num, 0, 4) . substr($num, 5) . '@s.whatsapp.net';
        }
        $marca = implode(',', array_fill(0, count($jids), '?'));

        $st = $pdo->prepare("SELECT COUNT(*) FROM whatsapp_fila
                              WHERE comando IS NOT NULL AND comando <> '' AND pedido_por IN ($marca)");
        $st->execute($jids);
        $pedidos = (int)$st->fetchColumn();
        if (!$pedidos) return $vazio;

        $st = $pdo->prepare("SELECT comando, COUNT(*) AS n FROM whatsapp_fila
                              WHERE comando IS NOT NULL AND comando <> '' AND pedido_por IN ($marca)
                           GROUP BY comando ORDER BY n DESC LIMIT 1");
        $st->execute($jids);
        $fav = $st->fetch(PDO::FETCH_ASSOC) ?: null;

        // A posição dele entre todo mundo que já pediu comando.
        $st = $pdo->prepare("SELECT COUNT(*) + 1 FROM (
                               SELECT pedido_por, COUNT(*) AS n FROM whatsapp_fila
                                WHERE comando IS NOT NULL AND comando <> ''
                             GROUP BY pedido_por) z WHERE z.n > ?");
        $st->execute([$pedidos]);

        return ['bot_pedidos'    => $pedidos,
                'bot_favorito'   => $fav ? $fav['comando'] : null,
                'bot_favorito_n' => $fav ? (int)$fav['n'] : 0,
                'bot_posicao'    => (int)$st->fetchColumn()];
    } catch (Throwable $e) { return $vazio; }
}

/**
 * A retrospectiva de um GM.
 *
 * Limite conhecido: a pontuação e as trocas são do time que ele tem HOJE. Quem
 * trocou de time entre sprints (acontece na RISE e na ROOKIE) perde o que fez
 * no time antigo, porque o jogo não guarda histórico de quem foi dono do quê —
 * só o dono atual, em teams.user_id. Consertar isso é mexer no banco, não aqui.
 */
function retroDoUsuario(PDO $pdo, int $uid): ?array
{
    $st = $pdo->prepare("
      SELECT u.id AS uid, u.name AS gm, u.email,
             DATE_FORMAT(u.created_at,'%d/%m/%Y') AS entrou,
             DATE_FORMAT(u.created_at,'%m') AS entrou_mes,
             t.id AS tid, t.league AS liga, CONCAT(t.city,' ',t.name) AS time,
             (SELECT COUNT(*) FROM (
                 SELECT from_team_id AS x FROM trades WHERE status='accepted'
                 UNION ALL SELECT to_team_id FROM trades WHERE status='accepted'
                 UNION ALL SELECT mtt.team_id FROM multi_trade_teams mtt
                           JOIN multi_trades mt ON mt.id=mtt.trade_id WHERE mt.status='accepted'
               ) z WHERE z.x = t.id) AS trocas,
             (SELECT COUNT(*) FROM trades x WHERE x.from_team_id = t.id) AS propostas,
             (SELECT COUNT(*) FROM season_history sh WHERE sh.champion_team_id = t.id) AS titulos,
             (SELECT COUNT(*) FROM season_history sh WHERE sh.runner_up_team_id = t.id) AS vices,
             (SELECT COUNT(*) FROM season_history sh WHERE sh.mvp_team_id = t.id) AS mvps,
             (SELECT COALESCE(SUM(points),0) FROM team_season_points z WHERE z.team_id = t.id) AS pontos,
             (SELECT COALESCE(MAX(points),0) FROM team_season_points z WHERE z.team_id = t.id) AS melhor,
             (SELECT COUNT(*) FROM team_punishments tp
               WHERE tp.team_id = t.id AND tp.reverted_at IS NULL AND tp.type NOT LIKE '%AVISO%') AS punicoes,
             (SELECT COUNT(*) FROM team_punishments tp
               WHERE tp.team_id = t.id AND tp.type LIKE '%AVISO%') AS avisos,
             (SELECT COUNT(*) FROM players p WHERE p.team_id = t.id) AS elenco,
             (SELECT ROUND(AVG(p.ovr),1) FROM players p WHERE p.team_id = t.id) AS ovr_medio,
             (SELECT p.name FROM players p WHERE p.team_id = t.id ORDER BY p.ovr DESC, p.id LIMIT 1) AS estrela,
             (SELECT COALESCE(MAX(p.ovr),0) FROM players p WHERE p.team_id = t.id) AS estrela_ovr,
             (SELECT COUNT(*) FROM picks pk WHERE pk.team_id = t.id) AS picks,
             (SELECT COALESCE(SUM(l.amount),0) FROM team_coins_log l
               WHERE l.team_id = t.id AND l.amount > 0) AS moedas_ganhas,
             (SELECT COALESCE(ABS(SUM(l.amount)),0) FROM team_coins_log l
               WHERE l.team_id = t.id AND l.amount < 0) AS moedas_gastas,
             /* O pico vem de balance_after, o saldo que o proprio log gravou na
                hora. Nao da pra fazer ganhas-gastas e chamar de saldo: o log
                esta fora de sincronia com teams.moedas (ha gasto que nao foi
                registrado), e aquela conta dava numero negativo que nunca
                existiu na conta de ninguem. */
             (SELECT COALESCE(MAX(l.balance_after),0) FROM team_coins_log l
               WHERE l.team_id = t.id) AS moedas_pico,
             (SELECT COALESCE(t.moedas,0)) AS moedas_agora,
             (SELECT COUNT(*) FROM trade_items ti JOIN trades tr ON tr.id = ti.trade_id
               WHERE tr.status='accepted' AND (tr.from_team_id = t.id OR tr.to_team_id = t.id)) AS pecas,
             (SELECT COUNT(*) FROM draft_order dor
               WHERE dor.team_id = t.id AND dor.picked_player_id IS NOT NULL) AS draft_escolhas,
             (SELECT COUNT(*) FROM leilao_propostas lp WHERE lp.team_id = t.id) AS leilao,
             (SELECT COUNT(*) FROM querido_votos qv WHERE qv.voter_team_id = t.id) AS querido_deu,
             (SELECT COUNT(*) FROM querido_votos qv WHERE qv.voted_team_id = t.id) AS querido_recebeu,
             (SELECT COALESCE(SUM(ss.position = 1),0) FROM season_standings ss
               WHERE ss.team_id = t.id) AS conf_primeiro,
             (SELECT COUNT(*) FROM season_awards sa WHERE sa.team_id = t.id) AS premios,
             (SELECT COUNT(*) FROM pathetic_noticias nn WHERE nn.autor_id = u.id AND nn.publicada = 1) AS materias,
             (SELECT COALESCE(SUM(nn.views),0) FROM pathetic_noticias nn
               WHERE nn.autor_id = u.id AND nn.publicada = 1) AS materias_views,
             (SELECT COUNT(*) FROM series_usuario sx WHERE sx.user_id = u.id) AS series,
             (SELECT COUNT(*) FROM copa_votos cv WHERE cv.user_id = u.id) AS votos_copa,
             /* Palpites e acertos. Nao entra valor apostado: todo palpite da
                FBA vale 1.00 com odd 1.00, entao somar valor e recontar o
                numero de palpites com outro nome. O que diz alguma coisa e a
                taxa de acerto. */
             (SELECT COUNT(*) FROM palpites pa WHERE pa.id_usuario = u.id) AS palpites,
             (SELECT COALESCE(g.acertos_eventos,0) FROM games_usuarios g WHERE g.id = u.id) AS acertos,
             (SELECT COUNT(*) FROM copero_carreiras cc WHERE cc.id_usuario = u.id) AS copero_carreiras,
             (SELECT COALESCE(SUM(cc.gols),0) FROM copero_carreiras cc WHERE cc.id_usuario = u.id) AS copero_gols,
             (SELECT COALESCE(SUM(cc.titulos),0) FROM copero_carreiras cc WHERE cc.id_usuario = u.id) AS copero_titulos,
             (SELECT COUNT(*) FROM teams z WHERE z.league = t.league) AS times_na_liga
        FROM users u JOIN teams t ON t.user_id = u.id
       WHERE u.id = ? LIMIT 1");
    $st->execute([$uid]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) return null;

    $tid = (int)$g['tid'];
    foreach (['trocas','propostas','titulos','vices','mvps','pontos','melhor','punicoes','avisos',
              'elenco','estrela_ovr','picks','moedas_ganhas','moedas_gastas','moedas_pico',
              'moedas_agora','pecas','draft_escolhas','leilao','querido_deu','querido_recebeu',
              'conf_primeiro','premios','palpites','acertos','materias',
              'materias_views','series','votos_copa','copero_carreiras',
              'copero_gols','copero_titulos','times_na_liga'] as $k) {
        $g[$k] = (int)$g[$k];
    }
    $g['ovr_medio'] = $g['ovr_medio'] !== null ? (float)$g['ovr_medio'] : null;

    $g['parceiros'] = array_map(
        fn($p) => ['time' => $p['time'], 'gm' => $p['gm'], 'n' => (int)$p['n']],
        retroParceiros($pdo, $tid)
    );
    $g['premiados'] = retroPremiados($pdo, $tid);
    $g['artilheiro'] = retroArtilheiro($pdo, $tid);

    // Com quantos times diferentes ele fechou troca (o 1x1 é o que tem as duas
    // pontas identificadas; a multi não diz quem negociou com quem).
    $st = $pdo->prepare("SELECT COUNT(DISTINCT CASE WHEN from_team_id = ? THEN to_team_id ELSE from_team_id END)
                           FROM trades WHERE status='accepted' AND (from_team_id = ? OR to_team_id = ?)");
    $st->execute([$tid, $tid, $tid]);
    $g['diferentes'] = (int)$st->fetchColumn();

    $g['sprints'] = retroPontosPorSprint($pdo, $tid);
    $g['temporadas'] = array_sum(array_map('count', $g['sprints']));

    /* Por onde o time andou: a liga de cada temporada pontuada, comprimida
       nas mudanças (NEXT, NEXT, ELITE vira NEXT → ELITE). team_season_points
       guarda a liga da época — é o que deixa reconstruir a escalada mesmo
       antes do teams_historico existir (ele só nasceu em 04/12/2026).
       A ordem vem de seasons.sprint_id, NUNCA de tsp.sprint_number: um
       backfill de 16/06/2026 gravou 324 linhas com o ID da edição (27) na
       coluna de número, e ordenar por ela inventava uma volta pra NEXT que
       nunca existiu. retroPontosPorSprint desvia do mesmo buraco. */
    $st = $pdo->prepare("SELECT tsp.league FROM team_season_points tsp
                           JOIN seasons s ON s.id = tsp.season_id
                          WHERE tsp.team_id = ?
                       ORDER BY s.sprint_id, s.season_number");
    $st->execute([$tid]);
    $seq = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $l) {
        if (!$seq || end($seq) !== $l) $seq[] = $l;
    }
    $g['ligas'] = $seq;

    $g['jogos'] = retroJogosDoUsuario($pdo, (int)$g['uid']);
    $g['jogadas'] = array_sum(array_column($g['jogos'], 'jogadas'));
    $g['seg'] = array_sum(array_column($g['jogos'], 'seg'));

    $g = array_merge($g, retroBotDoUsuario($pdo, (int)$g['uid']));

    return $g;
}

/** O retrato da liga, refeito no máximo a cada RETRO_CACHE_HORAS. */
function retroDaLiga(PDO $pdo, bool $forcar = false): array
{
    retroGaranteCache($pdo);
    $chave = 'liga_' . RETRO_ANO;

    if (!$forcar) {
        $st = $pdo->prepare("SELECT payload FROM retrospectiva_cache
                              WHERE chave = ? AND criado_em > (NOW() - INTERVAL ? HOUR)");
        $st->execute([$chave, RETRO_CACHE_HORAS]);
        $raw = $st->fetchColumn();
        if ($raw) {
            $d = json_decode((string)$raw, true);
            if (is_array($d)) { $d['do_cache'] = true; return $d; }
        }

        /* Cache vencido, e talvez a liga inteira batendo aqui ao mesmo tempo
           (no lançamento o servidor recusou conexão no pico). Só UM request
           refaz o censo: quem conseguir renovar o carimbo abaixo. Os outros
           servem o retrato de ontem, que pra retrospectiva não faz diferença
           nenhuma — melhor dado de ontem do que conexão recusada hoje. */
        $lock = $pdo->prepare("UPDATE retrospectiva_cache SET criado_em = NOW()
                                WHERE chave = ? AND criado_em <= (NOW() - INTERVAL ? HOUR)");
        $lock->execute([$chave, RETRO_CACHE_HORAS]);
        if ($lock->rowCount() === 0) {
            $st = $pdo->prepare("SELECT payload FROM retrospectiva_cache WHERE chave = ?");
            $st->execute([$chave]);
            $raw = $st->fetchColumn();
            if ($raw) {
                $d = json_decode((string)$raw, true);
                if (is_array($d)) { $d['do_cache'] = true; return $d; }
            }
            // sem linha nenhuma (primeira vez): segue e monta.
        }
    }

    $um = function (string $sql) use ($pdo) {
        try { return (int)$pdo->query($sql)->fetchColumn(); }
        catch (Throwable $e) { error_log('[retro] ' . $e->getMessage()); return 0; }
    };

    $d = ['ano' => RETRO_ANO, 'do_cache' => false];

    $d['gms']        = $um("SELECT COUNT(*) FROM users");
    $d['times']      = $um("SELECT COUNT(*) FROM teams");
    $d['sprints']    = $um("SELECT COUNT(*) FROM sprints");
    $d['temporadas'] = $um("SELECT COUNT(*) FROM seasons");
    $d['registradas']= $um("SELECT COUNT(*) FROM season_history");
    $d['propostas']  = $um("SELECT COUNT(*) FROM trades") + $um("SELECT COUNT(*) FROM multi_trades");
    $d['fechadas']   = $um("SELECT COUNT(*) FROM trades WHERE status='accepted'")
                     + $um("SELECT COUNT(*) FROM multi_trades WHERE status='accepted'");
    $d['premios']    = $um("SELECT COUNT(*) FROM season_awards");
    $d['drafts']     = $um("SELECT COUNT(*) FROM draft_sessions WHERE status='completed'");
    $d['punicoes']   = $um("SELECT COUNT(*) FROM team_punishments
                             WHERE reverted_at IS NULL AND type NOT LIKE '%AVISO%'");
    $d['avisos']     = $um("SELECT COUNT(*) FROM team_punishments WHERE type LIKE '%AVISO%'");
    $d['materias']   = $um("SELECT COUNT(*) FROM pathetic_noticias WHERE publicada=1");
    $d['leituras']   = $um("SELECT COALESCE(SUM(views),0) FROM pathetic_noticias WHERE publicada=1");
    $d['msgs']       = $um("SELECT COUNT(*) FROM whatsapp_fila");
    $d['comandos']   = $um("SELECT COUNT(*) FROM whatsapp_fila WHERE comando IS NOT NULL AND comando<>''");
    $d['dias_bot']   = $um("SELECT COALESCE(DATEDIFF(MAX(created_at), MIN(created_at)),0)+1 FROM whatsapp_fila");
    $d['bot_pessoas']= $um("SELECT COUNT(DISTINCT pedido_por) FROM whatsapp_fila
                             WHERE comando IS NOT NULL AND comando<>''");

    // As mensagens do bot separadas por liga (o grupo diz de que liga ele é).
    try {
        $d['bot_por_liga'] = array_map(
            fn($r) => ['liga' => $r['liga'], 'n' => (int)$r['n']],
            $pdo->query("SELECT COALESCE(NULLIF(g.liga,''),'Geral') AS liga, COUNT(*) AS n
                           FROM whatsapp_fila f
                           JOIN whatsapp_grupos_comando g ON g.jid = f.destino
                       GROUP BY COALESCE(NULLIF(g.liga,''),'Geral')
                       ORDER BY n DESC")->fetchAll(PDO::FETCH_ASSOC)
        );
    } catch (Throwable $e) { $d['bot_por_liga'] = []; }
    $d['copero_jogos'] = $um("SELECT COALESCE(SUM(jogos),0) FROM copero_carreiras");
    $d['copero_gols']  = $um("SELECT COALESCE(SUM(gols),0) FROM copero_carreiras");
    $d['votos_copa']   = $um("SELECT COUNT(*) FROM copa_votos");
    $d['palpites']     = $um("SELECT COUNT(*) FROM palpites");
    $d['acertos']      = $um("SELECT COALESCE(SUM(acertos_eventos),0) FROM games_usuarios");

    // O resto da FBA que não é troca nem jogo: o que a liga moveu no ano.
    $d['pecas']        = $um("SELECT COUNT(*) FROM trade_items ti JOIN trades tr ON tr.id=ti.trade_id
                               WHERE tr.status='accepted'")
                       + $um("SELECT COUNT(*) FROM multi_trade_items mti JOIN multi_trades mt
                                ON mt.id=mti.trade_id WHERE mt.status='accepted'");
    $d['mudaram']      = $um("SELECT COUNT(*) FROM (SELECT team_id FROM team_season_points
                               GROUP BY team_id HAVING COUNT(DISTINCT league) > 1) z");
    $d['vagas_draft']  = $um("SELECT COUNT(*) FROM draft_order");
    $d['escolhas']     = $um("SELECT COUNT(*) FROM draft_order WHERE picked_player_id IS NOT NULL");
    $d['leiloes']      = $um("SELECT COUNT(*) FROM leilao_propostas");
    $d['fa']           = $um("SELECT COUNT(*) FROM fa_request_offers");
    $d['querido']      = $um("SELECT COUNT(*) FROM querido_votos");
    $d['jogadores']    = $um("SELECT COUNT(*) FROM players");
    $d['linhas_stats'] = $um("SELECT COUNT(*) FROM player_season_log");
    $d['moedas_dadas'] = $um("SELECT COALESCE(SUM(amount),0) FROM team_coins_log WHERE amount>0");
    $d['moedas_gastas']= $um("SELECT COALESCE(ABS(SUM(amount)),0) FROM team_coins_log WHERE amount<0");

    // O jogador mais trocado do ano — o que mais mudou de camisa.
    try {
        $r = $pdo->query("SELECT p.name AS nome, COUNT(*) AS n
                            FROM trade_items ti
                            JOIN trades tr ON tr.id = ti.trade_id
                            JOIN players p ON p.id = ti.player_id
                           WHERE tr.status='accepted' AND ti.player_id IS NOT NULL
                        GROUP BY p.id, p.name ORDER BY n DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $d['mais_trocado'] = $r ? ['nome' => $r['nome'], 'n' => (int)$r['n']] : null;
    } catch (Throwable $e) { $d['mais_trocado'] = null; }

    // O GM que mais mexeu no mercado.
    try {
        $d['mercadores'] = $pdo->query("
            WITH par AS (
              SELECT from_team_id AS tid FROM trades WHERE status='accepted'
              UNION ALL SELECT to_team_id FROM trades WHERE status='accepted'
            )
            SELECT CONCAT(t.city,' ',t.name) AS time, COALESCE(u.name,'sem GM') AS gm, COUNT(*) AS n
              FROM par JOIN teams t ON t.id = par.tid
              LEFT JOIN users u ON u.id = t.user_id
          GROUP BY t.id, time, gm ORDER BY n DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $d['mercadores'] = []; }

    try {
        $d['top_comandos'] = $pdo->query("SELECT comando, COUNT(*) AS n FROM whatsapp_fila
                                           WHERE comando IS NOT NULL AND comando<>''
                                        GROUP BY comando ORDER BY n DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $d['top_comandos'] = []; }

    // Quem mais levantou taça em cada liga.
    try {
        $d['campeoes'] = $pdo->query("
            SELECT sh.league AS liga, CONCAT(tc.city,' ',tc.name) AS time,
                   COALESCE(u.name,'sem GM') AS gm, COUNT(*) AS n
              FROM season_history sh
              JOIN teams tc ON tc.id = sh.champion_team_id
              LEFT JOIN users u ON u.id = tc.user_id
          GROUP BY sh.league, tc.id, time, gm
          ORDER BY sh.league, n DESC")->fetchAll(PDO::FETCH_ASSOC);
        // Uma linha por liga: a primeira de cada, que o ORDER BY já deixou no topo.
        $vistas = [];
        $d['campeoes'] = array_values(array_filter($d['campeoes'], function ($r) use (&$vistas) {
            if (isset($vistas[$r['liga']])) return false;
            $vistas[$r['liga']] = true;
            return true;
        }));
    } catch (Throwable $e) { $d['campeoes'] = []; }

    // O censo do menu Games — a parte cara, e o motivo do cache existir.
    $jogos = [];
    foreach (JOGOS_CATALOGO as $j) {
        try { $r = retroJogo($pdo, $j, null); }
        catch (Throwable $e) { error_log('[retro] ' . $j['nome'] . ': ' . $e->getMessage()); continue; }
        if ($r['jogadas'] > 0) {
            $jogos[] = ['nome' => $j['nome'], 'jogadas' => $r['jogadas'], 'seg' => $r['seg'],
                        'gms' => $r['gms'], 'diario' => $j['tempo'] === 'diario'];
        }
    }
    usort($jogos, fn($a, $b) => $b['jogadas'] <=> $a['jogadas']);
    $d['jogos'] = $jogos;
    $d['jogadas_games'] = array_sum(array_column($jogos, 'jogadas'));
    $d['seg_games'] = array_sum(array_column($jogos, 'seg'));
    $d['jogos_no_menu'] = count($jogos);
    $d['gms_que_jogaram'] = $jogos ? max(array_column($jogos, 'gms')) : 0;

    $st = $pdo->prepare("REPLACE INTO retrospectiva_cache (chave, payload, criado_em) VALUES (?, ?, NOW())");
    $st->execute([$chave, json_encode($d, JSON_UNESCAPED_UNICODE)]);

    return $d;
}
