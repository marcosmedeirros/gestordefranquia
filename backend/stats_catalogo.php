<?php
/**
 * O QUE A LIGA SABE RESPONDER — o catálogo da busca de estatísticas.
 *
 * A página de estatísticas tinha 29 rankings fixos: quem fez a pergunta que
 * algum deles responde, acha; quem quer "mais rebotes na temporada 5" não
 * tinha onde perguntar. Este arquivo é a lista do que dá pra perguntar, e o
 * `stats-busca.php` é quem interpreta a frase e escolhe daqui.
 *
 * Cada entrada diz COMO se calcula, não só o nome. O SQL mora aqui porque a
 * alternativa era o endpoint montar consulta a partir de texto do usuário —
 * e aí a diferença entre uma busca e uma injeção é um descuido.
 *
 * REGRA DE JOGOS MÍNIMOS: uma média de 40 pontos em 2 jogos não é um
 * recorde, é uma amostra. O mínimo é por temporada e o usuário pode baixar,
 * mas o padrão protege o ranking de virar lista de quem jogou pouco.
 */

const STATS_MIN_JOGOS = 20;

/** As métricas de jogador que vêm de player_season_stats. */
function statsMetricasJogador(): array
{
    return [
        'pts' => ['coluna' => 'pts_pg', 'label' => 'Pontos',      'curto' => 'PTS', 'palavras' => ['ponto', 'pontos', 'pontuacao', 'pontuacoes', 'cestinha', 'pts', 'scoring']],
        'reb' => ['coluna' => 'reb_pg', 'label' => 'Rebotes',     'curto' => 'REB', 'palavras' => ['rebote', 'rebotes', 'reb', 'rebound']],
        'ast' => ['coluna' => 'ast_pg', 'label' => 'Assistências','curto' => 'AST', 'palavras' => ['assistencia', 'assistencias', 'ast', 'passe', 'passes', 'garcom']],
        'stl' => ['coluna' => 'stl_pg', 'label' => 'Roubos',      'curto' => 'STL', 'palavras' => ['roubo', 'roubos', 'roubada', 'stl', 'steal', 'steals']],
        'blk' => ['coluna' => 'blk_pg', 'label' => 'Tocos',       'curto' => 'BLK', 'palavras' => ['toco', 'tocos', 'blk', 'block', 'bloqueio', 'bloqueios', 'tapa']],
        'min' => ['coluna' => 'min_pg', 'label' => 'Minutos',     'curto' => 'MIN', 'palavras' => ['minuto', 'minutos', 'min', 'tempo de quadra']],
        'fg'  => ['coluna' => 'fg_pct', 'label' => 'Aproveitamento', 'curto' => 'FG%', 'palavras' => ['aproveitamento', 'fg', 'arremesso', 'acerto', 'porcentagem']],
        'jogos' => ['coluna' => 'games', 'label' => 'Jogos',      'curto' => 'J',   'palavras' => ['jogo', 'jogos', 'partida', 'partidas', 'games']],
    ];
}

/** As palavras que dizem se a pergunta é sobre time, e não sobre jogador. */
function statsPalavrasDeTime(): array
{
    return ['time', 'times', 'franquia', 'franquias', 'equipe', 'equipes', 'clube', 'clubes'];
}

/**
 * As perguntas sobre TIME que não são "maior média de X": elas se respondem
 * contando temporadas, não somando colunas.
 */
function statsPerguntasDeTime(): array
{
    return [
        'vezes_posicao' => [
            'label'    => 'Vezes em cada posição',
            'palavras' => ['ficou mais em', 'mais vezes em', 'vezes em', 'terminou em', 'posicao'],
        ],
        'titulos' => [
            'label'    => 'Títulos',
            'palavras' => ['titulo', 'titulos', 'campeao', 'campeoes', 'campea', 'taça', 'taca'],
        ],
        'vices' => [
            'label'    => 'Vices',
            'palavras' => ['vice', 'vices', 'vice-campeao', 'segundo lugar'],
        ],
        'playoffs' => [
            'label'    => 'Aparições no playoff',
            'palavras' => ['playoff', 'playoffs', 'classificou', 'classificacoes'],
        ],
        'pontos_liga' => [
            'label'    => 'Pontos no ranking da liga',
            'palavras' => ['ponto', 'pontos', 'ranking', 'pontuacao'],
        ],
    ];
}

/** O que a tela oferece de pronto pra quem não sabe o que perguntar. */
function statsSugestoes(): array
{
    return [
        'Maiores pontuações',
        'Mais rebotes na temporada 5',
        'Mais assistências',
        'Mais tocos da história',
        'Maiores OVR',
        'Time que mais ficou em 1º',
        'Time que mais ficou em 6º',
        'Times com mais títulos',
        'Quem mais jogou',
        'Melhor aproveitamento',
    ];
}

/**
 * Tira acento e caixa pra comparar. O iconv com //TRANSLIT separa o acento
 * em vez de remover neste ambiente, e a comparação passa a falhar em
 * silêncio — por isso a tabela na mão.
 */
function statsNormalizar(string $s): string
{
    $de = ['á','à','ã','â','ä','é','è','ê','ë','í','ì','î','ï','ó','ò','õ','ô','ö','ú','ù','û','ü','ç','ñ',
           'Á','À','Ã','Â','Ä','É','È','Ê','Ë','Í','Ì','Î','Ï','Ó','Ò','Õ','Ô','Ö','Ú','Ù','Û','Ü','Ç','Ñ'];
    $pra = ['a','a','a','a','a','e','e','e','e','i','i','i','i','o','o','o','o','o','u','u','u','u','c','n',
            'a','a','a','a','a','e','e','e','e','i','i','i','i','o','o','o','o','o','u','u','u','u','c','n'];
    return trim(mb_strtolower(str_replace($de, $pra, $s)));
}

/**
 * AS TEMPORADAS DA EDIÇÃO EM ANDAMENTO, como subconsulta.
 *
 * O season_number recomeça a cada edição, e as tabelas de jogador guardam a
 * história inteira da liga: filtrar por `season_number = 5` traz a quinta
 * temporada de todas as edições que já existiram, somadas sem aviso. Na
 * ELITE isso são 4.675 linhas de elencos de um jogo que já foi desmontado
 * entrando no ranking de OVR da edição atual.
 *
 * O recorte certo é por season_id. Sem edição ativa, vale a mais recente —
 * senão a liga fica sem nenhuma estatística entre uma edição e outra.
 *
 * Devolve SQL para usar em `... AND season_id IN (...)`, sem parâmetros: a
 * liga entra escapada aqui dentro, já validada contra a lista fechada.
 */
function statsEdicaoAtivaSql(string $league): string
{
    if (!in_array($league, ['ELITE', 'NEXT', 'RISE', 'ROOKIE'], true)) $league = 'ELITE';
    return "(SELECT id FROM seasons WHERE league = '$league' AND sprint_id = COALESCE(
                (SELECT id FROM sprints WHERE league = '$league' AND status = 'active' ORDER BY id DESC LIMIT 1),
                (SELECT MAX(sprint_id) FROM seasons WHERE league = '$league')))";
}

/**
 * O CATÁLOGO INTEIRO, PRONTO PRA VIRAR LISTA.
 *
 * Digitar a pergunta só funciona pra quem já sabe o que pode pedir. Quem
 * abre a página pela primeira vez não tem como saber que existe "tocos" e
 * não existe "duplo-duplo" — e uma busca que não acha ensina a não usá-la.
 * A lista diz tudo que a liga sabe responder, de uma vez.
 *
 * Cada opção carrega o que a tela precisa pra se montar sozinha: se pede
 * temporada, se pede posição, e qual o rótulo do número.
 */
function statsOpcoes(): array
{
    $saida = [];

    foreach (statsMetricasJogador() as $chave => $m) {
        $saida[] = [
            'id'    => 'jog_' . $chave,
            'grupo' => 'Jogadores',
            'label' => ($chave === 'jogos' ? 'Quem mais jogou' : 'Maiores médias de ' . mb_strtolower($m['label'])),
            'pede_temporada' => true,
            'pede_posicao'   => false,
            'tem_inverso'    => $chave !== 'jogos',
        ];
    }

    $saida[] = [
        'id' => 'jog_ovr', 'grupo' => 'Jogadores', 'label' => 'Maiores OVR',
        'pede_temporada' => true, 'pede_posicao' => false, 'tem_inverso' => true,
    ];

    $saida[] = [
        'id' => 'time_posicao', 'grupo' => 'Times',
        'label' => 'Quem mais terminou em…',
        'pede_temporada' => false, 'pede_posicao' => true, 'tem_inverso' => false,
    ];
    foreach ([
        'titulos'     => 'Times com mais títulos',
        'vices'       => 'Times com mais vices',
        'playoffs'    => 'Times com mais idas ao playoff',
        'pontos_liga' => 'Times com mais pontos no ranking',
    ] as $k => $rot) {
        $saida[] = [
            'id' => 'time_' . $k, 'grupo' => 'Times', 'label' => $rot,
            'pede_temporada' => false, 'pede_posicao' => false, 'tem_inverso' => false,
        ];
    }

    return $saida;
}
