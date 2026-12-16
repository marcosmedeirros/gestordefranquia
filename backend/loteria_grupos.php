<?php
/**
 * OS GRUPOS DA LOTERIA DO DRAFT, num lugar só.
 *
 * Quem fica de fora do playoff entra na loteria dividido em quatro grupos,
 * e cada grupo tem um número de bolinhas. É daqui que saem as chances de
 * Top 3 e Top 5 que a tela mostra e que o bot responde.
 *
 * Vive fora do api/draft.php porque agora tem dois leitores: a tela da
 * loteria e o /loteria do WhatsApp. Com a regra escrita nos dois, bastaria
 * um ajuste num deles pra liga ver uma chance no site e outra no grupo — e
 * a pergunta "então qual é a minha chance?" não teria resposta.
 */

/** Quantos de cada conferência entram no playoff. O resto vai pra loteria. */
const LOTERIA_PLAYOFF_POR_CONF = 8;

/**
 * Os quatro grupos e quantas bolinhas cada um leva.
 *
 * As chances NÃO moram aqui. Elas eram números fixos ao lado de cada grupo —
 * 16%, 24%, 16%, 8% —, corretos enquanto os grupos tivessem exatamente 3, 7,
 * 4 e 2 times. Quando o play-in termina de um jeito que não cabe nesse molde,
 * os tamanhos mudam, o total de bolinhas muda junto e os números fixos passam
 * a descrever um sorteio que não é o que vai acontecer. Agora saem de
 * loteriaOdds(), calculadas em cima da urna que existe de fato.
 */
const LOTERIA_GRUPOS_META = [
    1 => ['label' => '3 piores recordes',              'balls' => 2],
    2 => ['label' => 'Melhores fora do play-in',       'balls' => 3],
    3 => ['label' => 'Eliminados no play-in',          'balls' => 2],
    4 => ['label' => 'Perdeu Jogo 2 Playin',              'balls' => 1],
];

/**
 * QUEM VAI PRA QUAL GRUPO.
 *
 * Dois grupos são fato de jogo e dois são consequência da campanha, e essa é
 * a distinção que faltava:
 *
 *  · G3 (caiu no play-in) e G4 (perdeu o 7x8) dependem de quem ganhou qual
 *    jogo. Nenhuma ordenação da tabela revela isso — o 12º pode não ter ido
 *    ao play-in e o 9º pode ter ido. Por isso são DECLARADOS pelo admin.
 *
 *  · G1 (3 piores) e G2 (o miolo) saem sozinhos da ordem da campanha.
 *
 * O G4 é o que mudou de verdade. Ele era "os 2 menos ruins que sobraram",
 * o que dava ao grupo o tamanho certo e as pessoas erradas: dois times que
 * sequer jogaram o play-in levavam o rótulo de derrotados nele — e a menor
 * chance da urna. Agora ninguém entra no G4 sem ser marcado. Um grupo vazio
 * é a resposta honesta quando ninguém declarou quem perdeu aquele jogo.
 *
 * O G3 ainda tem palpite: 9º e 10º da conferência costumam ser mesmo quem
 * caiu no play-in, e o palpite vale só pra quem o admin não marcou. Uma
 * marcação nunca desliga a dedução dos outros — marcar um time e ver os
 * outros quatro mudarem de grupo junto seria pior que não ter marcação.
 *
 * @param array $declarado [team_id => 1..4] o que o admin marcou
 * @return array [team_id => grupo]
 */
function loteriaDistribuirGrupos(array $ids, array $posicoes, array $declarado, callable $piorPrimeiro): array
{
    $grupoDe = [];
    foreach ($declarado as $tid => $g) {
        $g = (int)$g;
        if ($g >= 1 && $g <= 4) $grupoDe[(int)$tid] = $g;
    }

    foreach ($ids as $t) {
        if (isset($grupoDe[$t])) continue;
        $p = $posicoes[$t] ?? 0;
        if ($p === 9 || $p === 10) $grupoDe[$t] = 3;
    }

    $resto = array_values(array_filter($ids, fn($t) => !isset($grupoDe[$t])));
    usort($resto, $piorPrimeiro);
    foreach ($resto as $i => $t) $grupoDe[$t] = $i < 3 ? 1 : 2;

    return $grupoDe;
}

/**
 * As colunas que a loteria usa nasceram depois da tabela, e
 * CREATE TABLE IF NOT EXISTS não mexe em tabela que já existe — bancos
 * antigos chegam sem elas e o SELECT quebra. O erro de "já existe" é o
 * caso normal, não uma falha.
 */
function loteriaGarantirColunas(PDO $pdo): void
{
    foreach ([
        'overall_position    INT NULL',   // colocação geral da campanha (17 em diante)
        'draft_tail_position INT NULL',   // ordem de escolha entre os classificados
        'lottery_group       INT NULL',   // grupo declarado: 1..4
    ] as $coluna) {
        try { $pdo->exec('ALTER TABLE season_standings ADD COLUMN ' . $coluna); } catch (Throwable $e) { /* já existe */ }
    }
}

/**
 * A SPRINT QUE ESTÁ RODANDO NA LIGA.
 *
 * A liga é reiniciada a cada edição, e as temporadas anteriores continuam no
 * banco com a numeração que tinham. Sem este filtro, uma temporada de edição
 * passada — e a sessão de draft dela — reaparece disputando com a atual, e a
 * tela mostra a loteria de uma liga que não existe mais.
 *
 * Com mais de uma edição marcada como ativa, vale a de número maior: é a que
 * começou depois.
 *
 * @return int|null id da edição, ou null quando a liga não tem nenhuma
 */
function loteriaSprintAtiva(PDO $pdo, string $liga): ?int
{
    $st = $pdo->prepare("SELECT id FROM sprints
                          WHERE league = ? AND status = 'active'
                       ORDER BY sprint_number DESC, id DESC LIMIT 1");
    $st->execute([$liga]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int)$id;
}

/**
 * A LOTERIA DE UMA LIGA EM TEXTO, pro grupo do WhatsApp.
 *
 * Mostra a ordem já confirmada quando ela existe — depois do sorteio é isso
 * que a liga quer ver. Antes, mostra quem entra e com que chance: uma linha
 * por time, porque quem pergunta quer achar o próprio nome e ver um número.
 */
function loteriaTexto(PDO $pdo, string $liga): string
{
    loteriaGarantirColunas($pdo);
    $liga = strtoupper(trim($liga));
    if (!in_array($liga, ['ELITE', 'NEXT', 'RISE', 'ROOKIE'], true)) {
        return 'Liga não reconhecida. Use ELITE, NEXT, RISE ou ROOKIE.';
    }

    // Tudo daqui pra baixo é da edição em andamento: a liga recomeça a cada
    // uma, e a temporada 20 de uma edição encerrada não é a de ninguém hoje.
    $sprintAtiva = loteriaSprintAtiva($pdo, $liga);
    if ($sprintAtiva === null) return "A *{$liga}* não tem uma edição em andamento.";

    // A sessão de draft mais recente da liga.
    $st = $pdo->prepare("SELECT ds.id, ds.status, s.season_number
                           FROM draft_sessions ds
                           JOIN seasons s ON s.id = ds.season_id
                          WHERE ds.league = ? AND s.sprint_id = ?
                       ORDER BY s.season_number DESC, ds.id DESC LIMIT 1");
    $st->execute([$liga, $sprintAtiva]);
    $sessao = $st->fetch(PDO::FETCH_ASSOC);
    if (!$sessao) return "A *{$liga}* ainda não tem draft montado.";

    // Cerimônia no ar com escolha ainda por revelar: o que já saiu e quem falta.
    $aoVivo = loteriaTextoAoVivo($pdo, $liga, (int)$sessao['id'], (int)$sessao['season_number']);
    if ($aoVivo !== null) return $aoVivo;

    // Já confirmada? Então a loteria acabou, e o que vale é a ordem.
    $st = $pdo->prepare("SELECT do.pick_position, t.name AS time_nome
                           FROM draft_order do
                           JOIN teams t ON t.id = do.team_id
                          WHERE do.draft_session_id = ? AND do.round = 1
                       ORDER BY do.pick_position ASC");
    $st->execute([(int)$sessao['id']]);
    $ordem = $st->fetchAll(PDO::FETCH_ASSOC);
    /* Confirmada é com a 1ª ESCOLHA lá. Na NEXT de 15/09 o admin já tinha
       lançado as picks 6 a 14 antes de rodar a loteria, e o comando mostrava
       essa lista começando na 6ª como se fosse a ordem final. */
    if ($ordem && (int)$ordem[0]['pick_position'] === 1) {
        $l = ["🎲 *LOTERIA — {$liga}*", "_Ordem do draft · Temporada " . (int)$sessao['season_number'] . "_", ''];
        foreach ($ordem as $o) {
            $l[] = str_pad((string)(int)$o['pick_position'], 2, ' ', STR_PAD_LEFT) . '. ' . $o['time_nome'];
        }

        /* NÃO SAÍRAM: os times da liga que não são donos de nenhuma escolha da
           1ª rodada — trocaram a pick (ou perderam). A lista acima é por dono,
           então quem tem duas aparece duas vezes e quem não tem nenhuma sumia
           sem aviso; aqui ele aparece.

           Só com a 1ª rodada inteira gravada. Entre a última revelação e o
           "Confirmar e aplicar" as vagas dos classificados ainda não existem,
           e todos eles apareceriam aqui como se tivessem ficado sem escolha. */
        $stN = $pdo->prepare("SELECT COUNT(*) FROM teams WHERE league = ?");
        $stN->execute([$liga]);
        if (count($ordem) < (int)$stN->fetchColumn()) {
            $l[] = '';
            $l[] = '_As escolhas de quem foi aos playoffs entram quando a ordem for confirmada._';
            return implode("\n", $l);
        }
        $st = $pdo->prepare("SELECT t.name FROM teams t
                              WHERE t.league = ?
                                AND t.id NOT IN (SELECT o2.team_id FROM draft_order o2
                                                  WHERE o2.draft_session_id = ? AND o2.round = 1)
                           ORDER BY t.name");
        $st->execute([$liga, (int)$sessao['id']]);
        $semEscolha = $st->fetchAll(PDO::FETCH_COLUMN);
        if ($semEscolha) {
            $l[] = '';
            $l[] = '*Não saíram*';
            foreach ($semEscolha as $nome) $l[] = '• ' . $nome;
        }
        return implode("\n", $l);
    }

    // Ainda não sorteou: mostra quem entra e com que chance.
    $st = $pdo->prepare("SELECT s.id, s.season_number FROM seasons s
                          WHERE s.league = ? AND s.sprint_id = ?
                            AND EXISTS (SELECT 1 FROM season_standings ss WHERE ss.season_id = s.id)
                       ORDER BY s.season_number DESC, s.id DESC LIMIT 1");
    $st->execute([$liga, $sprintAtiva]);
    $temp = $st->fetch(PDO::FETCH_ASSOC);
    if (!$temp) return "A *{$liga}* ainda não tem classificação lançada — sem ela não dá pra montar a loteria.";

    $st = $pdo->prepare("SELECT ss.team_id, ss.position, COALESCE(ss.conference, t.conference) AS conference,
                                ss.wins, ss.points_for, ss.points_against, ss.overall_position,
                                ss.lottery_group,
                                t.name AS team_name
                           FROM season_standings ss
                           JOIN teams t ON t.id = ss.team_id
                          WHERE ss.season_id = ?");
    $st->execute([(int)$temp['id']]);
    $standings = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$standings) return "A *{$liga}* não tem posições registradas.";

    // O /loteria do grupo responde a mesma coisa que a tela: se a temporada
    // ainda não foi jogada, a chance é igual pra todo mundo lá também.
    $g = loteriaMontarGrupos($standings, !loteriaTemporadaFoiJogada($pdo, (int)$temp['id']), $pdo);
    if (!$g['elegiveis']) return "Ninguém ficou fora do playoff na *{$liga}*.";

    /* UMA LINHA POR TIME, com uma porcentagem só.
       A primeira versão separava por grupo e mostrava Top 3 e Top 5 — era
       fiel ao modelo e ilegível no celular. Quem pergunta quer achar o
       próprio time e ver um número.

       O número é o Top 3: é a faixa que decide a loteria, e o Top 5 conta a
       mesma história um degrau abaixo.

       A ordem é a da CAMPANHA, pior primeiro. Ordenar por porcentagem
       esconderia o que mais surpreende quem lê: neste desenho os três piores
       têm MENOS chance que o miolo, porque levam 2 bolinhas contra 3. */
    $ordenados = $g['elegiveis'];
    usort($ordenados, $g['pior_primeiro']);

    $l = ["🎲 *LOTERIA — {$liga}*", ''];
    foreach ($ordenados as $t) {
        $l[] = ($g['nomes'][$t] ?? ('#' . $t)) . ' — *' . number_format($g['top3'][$t] ?? 0, 1, ',', '') . '%*';
    }
    $l[] = '';
    $l[] = '_Chance de pegar uma das 3 primeiras escolhas._';
    return implode("\n", $l);
}

/**
 * A LOTERIA AO VIVO, pro /loteria no meio da cerimônia.
 *
 * Enquanto o admin revela as escolhas, o comando não sabia que havia sorteio
 * acontecendo: mostrava as chances de antes do sorteio, ou uma "ordem do
 * draft" só com as picks reveladas e o resto da urna listado como "não
 * saíram". Aqui ele mostra o que já saiu, em ordem, e quem ainda está na urna.
 *
 * NADA DO QUE FALTA É ADIANTADO. A transmissão guarda a ordem inteira, mas
 * daqui só sai a posição do que já foi revelado. Quem ainda está na urna vai em
 * ordem alfabética, sem vaga — o mesmo que qualquer um sabe olhando a tela.
 *
 * Devolve null quando não há cerimônia no ar ou quando tudo já foi revelado:
 * aí vale o texto de sempre.
 */
function loteriaTextoAoVivo(PDO $pdo, string $liga, int $sessaoId, int $temporada): ?string
{
    try {
        $st = $pdo->prepare('SELECT ordem, reveladas FROM lottery_broadcast WHERE draft_session_id = ?');
        $st->execute([$sessaoId]);
        $tr = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return null;   // tabela ainda não existe: nunca houve cerimônia
    }
    if (!$tr) return null;

    $ordem = json_decode((string)$tr['ordem'], true);
    if (!is_array($ordem) || !$ordem) return null;
    $reveladas = array_flip(array_filter(array_map('intval', explode(',', (string)$tr['reveladas']))));

    // A cerimônia é a das vagas sorteadas; a cauda dos classificados não é revelada.
    $vagas = [];
    foreach ($ordem as $i => $item) {
        if (!is_array($item)) continue;
        if (isset($item['source']) && $item['source'] !== 'lottery') continue;
        $pos = (int)($item['position'] ?? ($i + 1));
        if ($pos > 0) $vagas[$pos] = $item;
    }
    if (!$vagas) return null;
    $faltam = array_diff_key($vagas, $reveladas);
    if (!$faltam) return null;

    $stT = $pdo->prepare('SELECT id, name FROM teams WHERE league = ?');
    $stT->execute([$liga]);
    $nomes = [];
    foreach ($stT->fetchAll(PDO::FETCH_ASSOC) as $t) $nomes[(int)$t['id']] = (string)$t['name'];
    $nome = fn(int $id, string $reserva = '') => $nomes[$id] ?? ($reserva !== '' ? $reserva : '?');

    $l = ["🎲 *LOTERIA — {$liga} · ao vivo*", "_Draft da temporada {$temporada}_", ''];

    $saiu = array_intersect_key($vagas, $reveladas);
    if ($saiu) {
        ksort($saiu);
        $l[] = '*Já saíram*';
        foreach ($saiu as $pos => $item) {
            $dono = (int)($item['team_id'] ?? 0);
            $origem = (int)($item['origin_team_id'] ?? $dono);
            $l[] = "{$pos}ª " . $nome($dono, (string)($item['team_name'] ?? ''))
                 . ($origem && $origem !== $dono ? ' (via ' . $nome($origem, (string)($item['origin_name'] ?? '')) . ')' : '');
        }
        $l[] = '';
    } else {
        $l[] = '_Nenhuma escolha revelada ainda._';
        $l[] = '';
    }

    /* Quem ainda está na urna é QUEM TEM A PICK (pedido da liga, 17/09): é
       esse time que vai escolher, e é por ele que o grupo torce. Sem posição;
       quem tem mais de uma leva a contagem. */
    $posFaltam = array_keys($faltam);
    sort($posFaltam);
    $contiguas = $posFaltam === range($posFaltam[0], end($posFaltam));
    $rotulo = count($posFaltam) === 1 ? "pick {$posFaltam[0]}"
            : ($contiguas ? "picks {$posFaltam[0]} a " . end($posFaltam) : 'picks ' . implode(', ', $posFaltam));
    $vezes = [];
    foreach ($faltam as $item) {
        $n = $nome((int)($item['team_id'] ?? 0), (string)($item['team_name'] ?? ''));
        $vezes[$n] = ($vezes[$n] ?? 0) + 1;
    }
    uksort($vezes, fn($a, $b) => strnatcasecmp($a, $b));
    $l[] = "*Ainda na urna ({$rotulo})*";
    $l[] = implode(' · ', array_map(fn($n, $c) => $c > 1 ? "{$n} ×{$c}" : $n, array_keys($vezes), $vezes));
    return implode("\n", $l);
}

/**
 * Divide a classificação em quem foi pro playoff e quem entra na loteria,
 * e distribui os elegíveis nos quatro grupos.
 *
 * @param array $standings linhas de season_standings já com team_id,
 *        position, conference, wins, points_for, points_against,
 *        overall_position e team_name
 * @return array{elegiveis:array, playoff:array, grupo_de:array, bolinhas:array}
 */
/**
 * Esta temporada já foi disputada?
 *
 * O sinal é `playoff_results`: ele nasce quando a pontuação é registrada até
 * o fim, e é a única marca confiável de que a temporada aconteceu. Vitória
 * NÃO serve — a FBA nunca cadastra vitória, e o campo fica zerado em toda
 * liga, sempre. `overall_position` e `draft_tail_position` também não: só
 * aparecem quando o admin ajusta a ordem da loteria na mão.
 *
 * Na dúvida (erro de leitura), responde que jogou: manter o 3-2-1 erra menos
 * que zerar as chances de todo mundo.
 */
function loteriaTemporadaFoiJogada(PDO $pdo, int $seasonId): bool
{
    if ($seasonId <= 0) return false;
    try {
        // O playoff registrado é o sinal mais forte: ele só existe depois de a
        // temporada ter sido jogada até o fim.
        $st = $pdo->prepare('SELECT COUNT(*) FROM playoff_results WHERE season_id = ?');
        $st->execute([$seasonId]);
        if ((int)$st->fetchColumn() > 0) return true;

        /*
         * MAS A CLASSIFICAÇÃO LANÇADA TAMBÉM CONTA.
         *
         * Nem toda temporada chega aqui com playoff registrado: a NEXT lançou
         * a classificação inteira pelo card Pontuação — 30 times com posição,
         * e a ordem geral de quem ficou de fora — sem que o playoff virasse
         * linha em `playoff_results`. Olhando só pro playoff, a loteria dizia
         * "ninguém jogou" e punha os 30 times na urna com a mesma chance,
         * campeão junto com lanterna.
         *
         * A classificação só existe porque alguém a cadastrou. Se ela está
         * lá, a temporada aconteceu — e é dela que sai a ordem que a loteria
         * usa pra montar os grupos.
         */
        $st = $pdo->prepare('SELECT COUNT(*) FROM season_standings
                              WHERE season_id = ? AND COALESCE(position, 0) > 0');
        $st->execute([$seasonId]);
        return (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) {
        error_log('[loteriaTemporadaFoiJogada] ' . $e->getMessage());
        return true;
    }
}

/**
 * @param bool $semCampanhaForcado A temporada ainda não foi disputada. Quem
 *        sabe disso é quem consulta o banco; ver loteriaTemporadaFoiJogada().
 */
function loteriaMontarGrupos(array $standings, bool $semCampanhaForcado = false, ?PDO $pdo = null): array
{
    $byConf = [];
    foreach ($standings as $row) {
        $conf = $row['conference'] ?: 'UNICA';
        $byConf[$conf][] = $row;
    }
    foreach ($byConf as &$list) {
        usort($list, fn($a, $b) => (int)$a['position'] <=> (int)$b['position']);
    }
    unset($list);

    $pos = $wins = $pdiff = $overall = $nomes = $confDe = $declarado = [];
    $elegiveis = $playoff = [];

    foreach ($byConf as $conf => $list) {
        $corte = min(LOTERIA_PLAYOFF_POR_CONF, count($list));
        foreach ($list as $i => $row) {
            $tid = (int)$row['team_id'];
            $nomes[$tid]   = $row['team_name'] ?? ('Time #' . $tid);
            $confDe[$tid]  = $conf === 'UNICA' ? '' : $conf;
            $pos[$tid]     = (int)$row['position'];
            $wins[$tid]    = isset($row['wins']) ? (int)$row['wins'] : 0;
            $pdiff[$tid]   = (int)($row['points_for'] ?? 0) - (int)($row['points_against'] ?? 0);
            $overall[$tid] = ($row['overall_position'] ?? null) !== null ? (int)$row['overall_position'] : null;
            $declarado[$tid] = ($row['lottery_group'] ?? null) !== null ? (int)$row['lottery_group'] : null;
            if ($i < $corte) $playoff[] = $row; else $elegiveis[] = $row;
        }
    }

    /*
     * A MESMA REGRA DA LOTERIA OFICIAL — ver api/draft.php, $semCampanha.
     *
     * Temporada que ninguém jogou não tem "3 piores" nem playoff: todo mundo
     * entra na urna com a mesma chance. O sinal é o PLAYOFF REGISTRADO, que
     * nasce quando a pontuação é lançada até o fim — vitória não é
     * cadastrada na FBA e fica zerada em toda liga, sempre.
     *
     * Quem passa o flag é quem chamou, porque a consulta ao playoff mora no
     * banco e esta função só recebe as linhas da classificação.
     */
    $semCampanha = $semCampanhaForcado;
    if ($semCampanha && $playoff) {
        $elegiveis = array_merge($elegiveis, $playoff);
        $playoff = [];
    }

    $ids = array_map(fn($r) => (int)$r['team_id'], $elegiveis);

    /*
     * "PIOR CAMPANHA" É A ORDEM QUE O ADMIN DEFINIU. Nada de vitórias.
     *
     * A FBA não cadastra vitória — nunca cadastrou. O campo existe na tabela
     * e fica zerado em toda liga, então compará-lo era um passo que sempre
     * empatava e só servia pra fazer o desempate parecer mais fundamentado
     * do que é.
     *
     * Manda a ordem geral declarada (`overall_position`), que é lista única e
     * não empata os dois lados. Sem ela, vale `position` — a classificação
     * que sai do card Pontuação, que é justamente onde a ordem é definida.
     * Saldo de pontos fica no meio como desempate de quem tiver.
     */
    $piorPrimeiro = function ($a, $b) use ($pdiff, $pos, $overall) {
        $oa = $overall[$a] ?? null;
        $ob = $overall[$b] ?? null;
        if ($oa !== null && $ob !== null && $oa !== $ob) return $ob <=> $oa;
        if ($pdiff[$a] !== $pdiff[$b]) return $pdiff[$a] <=> $pdiff[$b];
        return $pos[$b] <=> $pos[$a];
    };

    $declaradoElegiveis = array_filter(
        array_intersect_key($declarado, array_flip($ids)),
        fn($g) => $g !== null
    );
    $grupoDe = loteriaDistribuirGrupos($ids, $pos, $declaradoElegiveis, $piorPrimeiro);

    $bolinhas = [];
    foreach ($ids as $t) {
        // Urna igual pra todos sem campanha, como na oficial.
        $g = $grupoDe[$t] ?? 2;
        $bolinhas[$t] = $semCampanha ? 1 : LOTERIA_GRUPOS_META[$g]['balls'];
    }

    /* PUNIÇÃO DE ODDS (REDUCAO_ODDS) — 09/12/2026.
       Tira bolinhas da urna do time punido. Entra AQUI, antes de
       loteriaOdds(), porque as chances são calculadas em cima desta urna:
       descontar depois faria a tela e o bot mostrarem uma porcentagem que
       não é a do sorteio, que é exatamente a divergência que este arquivo
       existe pra evitar.

       PISO DE UMA BOLINHA. Zerar seria tirar o time da loteria, que é pena
       de outro tamanho e não está no catálogo — ninguém sai da urna por uma
       punição de odds.

       Sem `$pdo` nada muda: quem chama sem conexão (um cálculo hipotético)
       continua vendo a urna limpa. */
    if ($pdo instanceof PDO && !$semCampanha) {
        require_once __DIR__ . '/punicoes_regras.php';
        foreach ($bolinhas as $t => $qtd) {
            $tirar = punicaoBolinhasAMenos($pdo, (int)$t);
            if ($tirar <= 0) continue;
            $bolinhas[$t] = max(1, (int)$qtd - $tirar);
        }
    }
    $odds = loteriaOdds($bolinhas);

    return [
        'sem_campanha' => $semCampanha,
        'elegiveis'    => $ids,
        'playoff'      => array_map(fn($r) => (int)$r['team_id'], $playoff),
        'grupo_de'     => $grupoDe,
        'bolinhas'     => $bolinhas,
        'top1'         => $odds['top1'],
        'top3'         => $odds['top3'],
        'top5'         => $odds['top5'],
        'declarado'    => $declaradoElegiveis,
        'nomes'        => $nomes,
        'conferencias' => $confDe,
        'posicoes'     => $pos,
        'ordem_geral'  => $overall,
        'pior_primeiro'=> $piorPrimeiro,
    ];
}

/**
 * AS CHANCES DE VERDADE, a partir das bolinhas que estão na urna.
 *
 * Antes as porcentagens eram números fixos ao lado de cada grupo — certas
 * enquanto os grupos tivessem exatamente 3, 7, 4 e 2 times. Quando o play-in
 * termina de um jeito que não cabe nesse molde, os tamanhos mudam, o total de
 * bolinhas muda junto e os números do quadro deixam de descrever o sorteio.
 *
 * Aqui a conta é feita em cima da urna que existe. O sorteio é ponderado e
 * SEM reposição, e sem renormalizar os pesos de quem sobra (regra da NBA), o
 * que dá a chance de um time com peso w sair na k-ésima bola:
 *
 *     P(1ª)  = w / T
 *     P(2ª)  = Σ  P(sair alguém de peso j primeiro) · w / (T − j)
 *     ...
 *
 * Times com o mesmo número de bolinhas têm exatamente a mesma chance, então
 * a conta roda uma vez por peso e não uma vez por time. O estado que importa
 * não é QUEM saiu, e sim quantos de cada peso saíram — são poucas
 * combinações até a 5ª bola, e o resultado é exato, não simulado.
 *
 * @param array $bolinhas  [team_id => nº de bolinhas]
 * @return array{top3: array<int,float>, top5: array<int,float>}  em %
 */
function loteriaOdds(array $bolinhas): array
{
    $total = 0;
    foreach ($bolinhas as $w) $total += (int)$w;
    if ($total <= 0) return ['top3' => [], 'top5' => []];

    $porPeso = [];
    foreach ($bolinhas as $w) {
        $w = (int)$w;
        if ($w > 0) $porPeso[$w] = ($porPeso[$w] ?? 0) + 1;
    }

    $porPesoResultado = [];
    foreach (array_keys($porPeso) as $wAlvo) {
        // O alvo sai do bolo: ele não pode ser sorteado antes de si mesmo.
        $disp = $porPeso;
        $disp[$wAlvo]--;

        $estados = ['' => ['c' => array_fill_keys(array_keys($porPeso), 0), 'p' => 1.0, 'r' => 0]];
        $acumulado = 0.0;
        $faixa = [];

        for ($k = 0; $k < 5; $k++) {
            foreach ($estados as $e) {
                $restante = $total - $e['r'];
                if ($restante <= 0) continue;
                $acumulado += $e['p'] * $wAlvo / $restante;
            }
            $faixa[$k + 1] = $acumulado;   // chance de estar entre as k+1 primeiras

            $novos = [];
            foreach ($estados as $e) {
                $restante = $total - $e['r'];
                if ($restante <= 0) continue;
                foreach ($disp as $j => $qtd) {
                    $sobram = $qtd - $e['c'][$j];
                    if ($sobram <= 0) continue;
                    $c = $e['c'];
                    $c[$j]++;
                    $chave = implode(',', $c);
                    if (!isset($novos[$chave])) $novos[$chave] = ['c' => $c, 'p' => 0.0, 'r' => $e['r'] + $j];
                    $novos[$chave]['p'] += $e['p'] * ($sobram * $j) / $restante;
                }
            }
            $estados = $novos;
        }
        $porPesoResultado[$wAlvo] = ['top1' => $faixa[1], 'top3' => $faixa[3], 'top5' => $faixa[5]];
    }

    $top1 = $top3 = $top5 = [];
    foreach ($bolinhas as $tid => $w) {
        $w = (int)$w;
        $top1[$tid] = $w > 0 ? round($porPesoResultado[$w]['top1'] * 100, 1) : 0.0;
        $top3[$tid] = $w > 0 ? round($porPesoResultado[$w]['top3'] * 100, 1) : 0.0;
        $top5[$tid] = $w > 0 ? round($porPesoResultado[$w]['top5'] * 100, 1) : 0.0;
    }
    return ['top1' => $top1, 'top3' => $top3, 'top5' => $top5];
}

/**
 * A MATRIZ COMPLETA: a chance de cada time terminar em CADA pick.
 *
 * As faixas Top 3 e Top 5 respondem "com que chance eu pego uma escolha
 * boa", mas somam 300% e 500% entre os times — três e cinco escolhas sendo
 * distribuídas —, e quem lê a tabela procurando um total de 100% não acha.
 * Aqui cada linha soma 100% (o time termina em alguma pick) e cada coluna
 * também (a pick vai pra alguém).
 *
 * É SIMULADA, e não calculada, por causa do piso de proteção: os 3 piores
 * não podem cair além da pick 12, e quando isso acontece eles trocam de
 * lugar com quem estiver na vaga mais funda do top-12. Essa troca depende da
 * ordem inteira que saiu, não da posição de um time só — não há fórmula
 * fechada pra ela como há pro sorteio puro.
 *
 * A semente é FIXA de propósito. Uma matriz que muda de casa decimal a cada
 * F5 destrói a confiança em toda a tela, e a liga não teria como saber se o
 * número mudou porque a urna mudou ou porque o acaso mudou. Mesma urna,
 * mesma matriz, sempre.
 *
 * @param array $bolinhas [team_id => bolinhas]
 * @param array $protegidos ids que não podem cair além de $pisoIdx (0-based)
 * @return array [team_id => [pick_1_based => pct]]
 */
function loteriaMatriz(array $bolinhas, array $protegidos = [], int $pisoIdx = 11, int $rodadas = 200000): array
{
    if (!$bolinhas) return [];

    $cache = loteriaMatrizCache($bolinhas, $protegidos, $pisoIdx, $rodadas);
    if ($cache !== null) return $cache;

    $ids = array_keys($bolinhas);
    $n = count($ids);
    $contagem = [];
    foreach ($ids as $t) $contagem[$t] = array_fill(0, $n, 0);

    mt_srand(20260827);
    for ($r = 0; $r < $rodadas; $r++) {
        // Sorteio ponderado sem reposição, sem renormalizar quem sobra —
        // o mesmo do api/draft.php.
        $pool = $bolinhas;
        $ordem = [];
        $total = array_sum($pool);
        while ($pool) {
            $sorteado = mt_rand(1, $total);
            $acumulado = 0;
            foreach ($pool as $tid => $peso) {
                $acumulado += $peso;
                if ($sorteado <= $acumulado) {
                    $ordem[] = $tid;
                    $total -= $peso;
                    unset($pool[$tid]);
                    break;
                }
            }
        }

        /* Ordem de atendimento sorteada, igual ao api/draft.php: quem é
           atendido primeiro fica com a vaga mais funda do top-12, e uma ordem
           fixa daria a três times de bolinhas iguais chances diferentes. */
        $ordemProtecao = $protegidos;
        shuffle($ordemProtecao);
        foreach ($ordemProtecao as $tid) {
            $idx = array_search($tid, $ordem, true);
            if ($idx === false || $idx <= $pisoIdx) continue;
            for ($j = $pisoIdx; $j >= 0; $j--) {
                if (!in_array($ordem[$j], $protegidos, true)) {
                    $troca = $ordem[$j];
                    $ordem[$j] = $tid;
                    $ordem[$idx] = $troca;
                    break;
                }
            }
        }

        foreach ($ordem as $pos => $tid) $contagem[$tid][$pos]++;
    }

    /* TIMES DE MESMA URNA TÊM A MESMA CHANCE — e precisam mostrar o mesmo
       número. Dois times com as mesmas bolinhas e o mesmo status de proteção
       são estatisticamente idênticos; o que os separava na tela era só o
       ruído da simulação, e ver 7,6 num e 7,8 no outro parece favorecimento.
       Somando as contagens dos iguais e dividindo pelo tamanho do bloco, o
       número passa a ser um só — e de quebra fica mais preciso, porque cada
       célula reúne a amostra de todos eles. */
    $blocos = [];
    foreach ($ids as $t) {
        $chave = $bolinhas[$t] . '|' . (in_array($t, $protegidos, true) ? 'p' : '-');
        $blocos[$chave][] = $t;
    }
    foreach ($blocos as $membros) {
        if (count($membros) < 2) continue;
        $soma = array_fill(0, $n, 0);
        foreach ($membros as $t) foreach ($contagem[$t] as $p => $q) $soma[$p] += $q;
        foreach ($membros as $t) foreach ($soma as $p => $q) $contagem[$t][$p] = $q / count($membros);
    }

    /* ARREDONDAMENTO QUE FECHA OS DOIS SENTIDOS.
       Nos valores exatos, linha e coluna somam 100 por construção: em toda
       rodada o time termina em exatamente uma pick, e cada pick recebe
       exatamente um time. É o arredondamento que estraga isso — e uma tabela
       que mostra 99,8 dá razão a quem desconfia da conta.

       Duas etapas. Primeiro cada linha é fechada com sobra: as células descem
       pro centésimo de baixo e os centésimos que faltam vão pras de maior
       resto. Depois as colunas são acertadas por troca DENTRO de cada linha —
       tirar um centésimo de uma célula e dar a outra da mesma linha mantém a
       linha fechada e move a diferença pra coluna que precisa. */
    $casas = 2;
    $escala = 10 ** $casas;          // centésimos
    $alvo   = 100 * $escala;

    $exatos = $celulas = [];
    foreach ($contagem as $tid => $porPos) {
        $restos = [];
        $acumulado = 0;
        foreach ($porPos as $pos => $qtd) {
            $valor = $qtd / $rodadas * 100 * $escala;   // em centésimos
            $exatos[$tid][$pos + 1] = $valor;
            $piso = (int)floor($valor);
            $celulas[$tid][$pos + 1] = $piso;
            $restos[$pos + 1] = $valor - $piso;
            $acumulado += $piso;
        }
        arsort($restos);
        foreach (array_keys($restos) as $pick) {
            if ($acumulado >= $alvo) break;
            $celulas[$tid][$pick]++;
            $acumulado++;
        }
    }

    $picks = range(1, $n);
    $tids  = array_keys($celulas);
    for ($volta = 0; $volta < 200; $volta++) {
        $somaCol = [];
        foreach ($picks as $p) {
            $s = 0;
            foreach ($tids as $t) $s += $celulas[$t][$p];
            $somaCol[$p] = $s;
        }
        $sobrando = array_keys(array_filter($somaCol, fn($s) => $s > $alvo));
        $faltando = array_keys(array_filter($somaCol, fn($s) => $s < $alvo));
        if (!$sobrando || !$faltando) break;

        $de = reset($sobrando);
        $para = reset($faltando);
        /* Move o centésimo na linha que menos sofre com isso: aquela cuja
           célula de origem está mais acima do valor real e a de destino mais
           abaixo. Célula que vale zero de verdade nunca recebe — os 3 piores
           precisam continuar vazios nas picks que o piso proíbe. */
        $melhorTid = null;
        $melhorGanho = -INF;
        foreach ($tids as $t) {
            if ($celulas[$t][$de] <= 0) continue;
            if ($exatos[$t][$para] <= 0) continue;
            $ganho = ($celulas[$t][$de] - $exatos[$t][$de]) + ($exatos[$t][$para] - $celulas[$t][$para]);
            if ($ganho > $melhorGanho) { $melhorGanho = $ganho; $melhorTid = $t; }
        }
        if ($melhorTid === null) break;   // nada a trocar sem inventar número
        $celulas[$melhorTid][$de]--;
        $celulas[$melhorTid][$para]++;
    }

    $matriz = [];
    foreach ($celulas as $tid => $linha) {
        ksort($linha);
        foreach ($linha as $pick => $centesimos) $matriz[$tid][$pick] = $centesimos / $escala;
    }

    loteriaMatrizCache($bolinhas, $protegidos, $pisoIdx, $rodadas, $matriz);
    return $matriz;
}

/**
 * Guarda a matriz em disco, chaveada pela urna que a gerou.
 *
 * A simulação leva mais de um segundo, e a prévia é recarregada a cada seta
 * clicada — sem isso, ajustar a ordem viraria uma espera. A chave inclui
 * tudo que muda o resultado, então uma urna diferente nunca lê a matriz de
 * outra. Falha de escrita é ignorada: sem cache a conta apenas refaz.
 */
function loteriaMatrizCache(array $bolinhas, array $protegidos, int $pisoIdx, int $rodadas, ?array $gravar = null): ?array
{
    ksort($bolinhas);
    sort($protegidos);
    /* A VERSÃO ENTRA NA CHAVE.
       Sem ela, mudar a forma de calcular não invalidava nada: a urna era a
       mesma, a chave era a mesma, e o servidor seguia entregando a matriz
       feita pelo cálculo antigo. Foi assim que uma tela recém-publicada com
       duas casas continuou mostrando números de uma casa só, com as colunas
       fora de 100. Toda mudança no cálculo mexe neste número. */
    $versaoDoCalculo = 3;
    $chave = md5(json_encode([$versaoDoCalculo, $bolinhas, $protegidos, $pisoIdx, $rodadas]));
    $arquivo = sys_get_temp_dir() . '/fba_loteria_matriz_' . $chave . '.json';

    if ($gravar === null) {
        if (!is_readable($arquivo)) return null;
        $conteudo = json_decode((string)file_get_contents($arquivo), true);
        return is_array($conteudo) ? $conteudo : null;
    }

    @file_put_contents($arquivo, json_encode($gravar));
    return null;
}

/* ─────────────────────────────────────────────────────────────────────
   A ORDEM TRAVADA
   ───────────────────────────────────────────────────────────────────── */

/**
 * O sorteio da urna: ponderado, sem reposição, do 1º ao último.
 *
 * Extraído de api/draft.php (run_lottery) pra poder rodar nos dois momentos
 * sem duas contas — a cerimônia e a travada do "Salvar temporada regular"
 * precisam sortear exatamente igual, senão a ordem guardada não é a ordem
 * que a liga conhece.
 *
 * @param array<int,int> $bolinhas  team_id => peso
 * @return int[]  team_ids na ordem em que saíram
 */
function loteriaSortearDaUrna(array $bolinhas): array
{
    $pool = $bolinhas;
    $ordem = [];
    while (!empty($pool)) {
        $soma = array_sum($pool);
        $rand = mt_rand(1, max(1, $soma));
        $cum = 0;
        $vencedor = null;
        foreach ($pool as $tid => $peso) {
            $cum += $peso;
            if ($rand <= $cum) { $vencedor = (int)$tid; break; }
        }
        if ($vencedor === null) $vencedor = (int)array_key_last($pool);
        $ordem[] = $vencedor;
        unset($pool[$vencedor]);
    }
    return $ordem;
}

/** A tabela da ordem travada. Nasce na primeira gravação. */
function loteriaGarantirTravada(PDO $pdo): void
{
    static $ok = false;
    if ($ok) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS loteria_ordem_travada (
            season_id INT NOT NULL PRIMARY KEY,
            league VARCHAR(20) NOT NULL,
            ordem TEXT NOT NULL,
            criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        /* AS BOLINHAS QUE A URNA USOU, guardadas junto com o resultado dela.
           A urna fecha no salvar da classificação e nada depois a muda. Só que
           a TELA recalcula as chances ao vivo, do banco — então marcar um
           grupo depois muda o que a liga lê sem mudar o que foi sorteado, e as
           duas versões convivem sem ninguém notar. Guardando aqui o retrato do
           que a urna usou, dá pra comparar com o de agora e parar quando
           divergirem. @see loteriaUrnaDivergente */
        try { $pdo->exec("ALTER TABLE loteria_ordem_travada ADD COLUMN bolinhas TEXT NULL AFTER ordem"); }
        catch (Throwable $e) { /* já existe */ }

        $ok = true;
    } catch (Throwable $e) {
        error_log('[loteria/travada] esquema: ' . $e->getMessage());
    }
}

/**
 * TRAVA A ORDEM DA LOTERIA no fechamento da temporada regular.
 *
 * O sorteio deixa de acontecer na cerimônia e passa a acontecer aqui, no
 * instante em que a classificação é salva: a partir desse clique a ordem já
 * existe, e nada que venha depois a muda — corrigir uma posição, mexer num
 * grupo, refazer as chances. A cerimônia passa a REVELAR o que já estava
 * guardado em vez de sortear na hora.
 *
 * GRAVA UMA VEZ SÓ (INSERT IGNORE). Um segundo salvamento — a correção que o
 * admin faz dias depois — não pode reabrir a urna, senão a trava não trava
 * nada: bastaria salvar de novo até sair a ordem desejada.
 *
 * As odds saem da classificação que acabou de ser salva, com os grupos
 * normais (3 piores com mais bolinhas). O sinal de "temporada jogada" que a
 * cerimônia usa é o playoff registrado, que só chega na etapa 2 — aqui ele
 * ainda não existe, e usá-lo faria a urna sortear com chance igual pra todos.
 * Classificação salva É campanha jogada, e é ela que manda neste momento.
 *
 * Não devolve nada e não aparece em tela nenhuma: quem lê é só a cerimônia.
 */
function loteriaTravarOrdem(PDO $pdo, int $seasonId, string $liga): void
{
    if ($seasonId <= 0) return;
    try {
        loteriaGarantirTravada($pdo);

        $st = $pdo->prepare("SELECT 1 FROM loteria_ordem_travada WHERE season_id = ?");
        $st->execute([$seasonId]);
        if ($st->fetchColumn()) return;   // já travada: não se sorteia duas vezes

        $st = $pdo->prepare("SELECT ss.team_id, ss.position, COALESCE(ss.conference, t.conference) AS conference,
                                    ss.wins, ss.points_for, ss.points_against, ss.overall_position,
                                    ss.lottery_group, t.name AS team_name
                               FROM season_standings ss
                               JOIN teams t ON t.id = ss.team_id
                              WHERE ss.season_id = ?");
        $st->execute([$seasonId]);
        $standings = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$standings) return;

        $g = loteriaMontarGrupos($standings, false, $pdo);
        if (empty($g['bolinhas'])) return;

        $ordem = loteriaSortearDaUrna($g['bolinhas']);
        if (!$ordem) return;

        /* Guarda o retrato das bolinhas junto: é ele que denuncia, depois, se
           alguém mexeu num grupo achando que mudava o sorteio. */
        $bolinhas = [];
        foreach ($g['bolinhas'] as $tid => $b) $bolinhas[(string)(int)$tid] = (int)$b;
        ksort($bolinhas);

        $pdo->prepare("INSERT IGNORE INTO loteria_ordem_travada (season_id, league, ordem, bolinhas) VALUES (?,?,?,?)")
            ->execute([$seasonId, strtoupper(trim($liga)), json_encode($ordem), json_encode($bolinhas)]);

        /* A URNA VIROU FATO: as penas de odds foram pagas.
           A baixa é aqui e em nenhum outro lugar. A tela e o bot montam a
           urna o tempo todo pra mostrar chance; se dessem baixa, a pena
           sumiria antes do sorteio e o time puniria em porcentagem mas
           sortearia com a urna cheia. @see backend/punicoes_regras.php */
        require_once __DIR__ . '/punicoes_regras.php';
        punicaoBaixarOddsDaLiga($pdo, (string)$liga);
    } catch (Throwable $e) {
        error_log('[loteria/travada] gravar: ' . $e->getMessage());
    }
}

/** A ordem travada de uma temporada, ou null. Só a cerimônia chama. */
/**
 * A URNA DE HOJE AINDA É A QUE FOI SORTEADA?
 *
 * A urna fecha no salvar da classificação e nada depois a muda — corrigir
 * posição, marcar um grupo, refazer as chances. Mas a TELA recalcula as
 * chances ao vivo, do banco, e o /loteria do bot também. Quem marca um grupo
 * depois de a urna fechar passa a ler uma coisa e a sortear outra, e as duas
 * versões convivem caladas.
 *
 * Em 27/09/2026 isso custou caro na ROOKIE: a classificação foi regravada
 * depois de a urna fechar, a tela passou a mostrar bolinhas que o sorteio não
 * tinha usado, e a liga anulou um sorteio que estava correto por causa da
 * divergência entre os dois números.
 *
 * Compara o retrato guardado com o de agora e devolve o que mudou, time a
 * time. Lista vazia = a urna descreve o que está no banco.
 *
 * @return array<int, array{antes:int, agora:int}>  [team_id => bolinhas]
 */
function loteriaUrnaDivergente(PDO $pdo, int $seasonId, array $bolinhasAgora): array
{
    if ($seasonId <= 0) return [];
    try {
        loteriaGarantirTravada($pdo);
        $st = $pdo->prepare("SELECT bolinhas FROM loteria_ordem_travada WHERE season_id = ?");
        $st->execute([$seasonId]);
        $json = $st->fetchColumn();
        // Urna antiga, fechada antes desta coluna existir: não dá pra comparar,
        // e inventar divergência travaria sorteio que sempre esteve certo.
        if (!$json) return [];

        $antes = json_decode((string)$json, true);
        if (!is_array($antes) || !$antes) return [];

        $dif = [];
        foreach ($antes as $tid => $b) {
            $tid = (int)$tid;
            $agora = (int)($bolinhasAgora[$tid] ?? 0);
            if ($agora !== (int)$b) $dif[$tid] = ['antes' => (int)$b, 'agora' => $agora];
        }
        foreach ($bolinhasAgora as $tid => $b) {
            $tid = (int)$tid;
            if (!array_key_exists((string)$tid, $antes) && !isset($dif[$tid])) {
                $dif[$tid] = ['antes' => 0, 'agora' => (int)$b];
            }
        }
        return $dif;
    } catch (Throwable $e) {
        error_log('[loteria/urna] comparar: ' . $e->getMessage());
        return [];
    }
}

function loteriaOrdemTravada(PDO $pdo, int $seasonId): ?array
{
    if ($seasonId <= 0) return null;
    try {
        loteriaGarantirTravada($pdo);
        $st = $pdo->prepare("SELECT ordem FROM loteria_ordem_travada WHERE season_id = ?");
        $st->execute([$seasonId]);
        $json = $st->fetchColumn();
        if (!$json) return null;
        $ordem = json_decode((string)$json, true);
        if (!is_array($ordem) || !$ordem) return null;
        return array_values(array_map('intval', $ordem));
    } catch (Throwable $e) {
        error_log('[loteria/travada] ler: ' . $e->getMessage());
        return null;
    }
}

/**
 * O HISTÓRICO DAS ORDENS SORTEADAS.
 *
 * `loteria_ordem_travada` guarda uma linha por temporada e é apagada quando o
 * sorteio é refeito. Sem este histórico, refazer perderia pra sempre a ordem
 * anterior — e ela é o registro de uma cerimônia que a liga inteira assistiu.
 */
function loteriaGarantirHistorico(PDO $pdo): void
{
    static $ok = false;
    if ($ok) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS loteria_ordem_historico (
            id INT AUTO_INCREMENT PRIMARY KEY,
            season_id INT NOT NULL,
            league VARCHAR(20) NOT NULL,
            ordem TEXT NOT NULL,
            draft_order_json LONGTEXT NULL,
            motivo VARCHAR(255) NULL,
            criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_season (season_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $ok = true;
    } catch (Throwable $e) {
        error_log('[loteria/historico] esquema: ' . $e->getMessage());
    }
}

/**
 * PODE REFAZER O SORTEIO DESTA TEMPORADA?
 *
 * Refazer só é seguro enquanto a ordem não virou fato consumado. Depois que
 * alguém escolhe um jogador, ou que uma proteção muda o dono de uma pick, a
 * ordem antiga já produziu efeito fora dela — e sortear de novo deixaria o
 * banco contando duas histórias.
 *
 * @return array{pode:bool, motivo:string, sessao:?array}
 */
function loteriaPodeRefazer(PDO $pdo, int $seasonId): array
{
    $naoPode = fn(string $m, ?array $s = null) => ['pode' => false, 'motivo' => $m, 'sessao' => $s];

    try {
        $st = $pdo->prepare("SELECT id, league, season_id, status, total_rounds
                               FROM draft_sessions WHERE season_id = ?
                              ORDER BY created_at DESC LIMIT 1");
        $st->execute([$seasonId]);
        $sessao = $st->fetch(PDO::FETCH_ASSOC);
        if (!$sessao) return $naoPode('Esta temporada não tem sessão de draft.');

        if (($sessao['status'] ?? '') !== 'setup') {
            return $naoPode('O draft já saiu de "setup" (está ' . $sessao['status'] . ').', $sessao);
        }

        $st = $pdo->prepare("SELECT COUNT(*) FROM draft_order
                              WHERE draft_session_id = ? AND picked_player_id IS NOT NULL");
        $st->execute([(int)$sessao['id']]);
        $escolhidas = (int)$st->fetchColumn();
        if ($escolhidas > 0) {
            return $naoPode("Já há $escolhidas escolha(s) feita(s) neste draft.", $sessao);
        }

        /* PROTEÇÃO RESOLVIDA É MUDANÇA DE DONO GRAVADA EM `picks`.
           protecaoResolverNoDraft só olha protegidas com
           protection_resolvida_em IS NULL, então as já resolvidas não seriam
           reavaliadas pela ordem nova: ficariam decididas por uma ordem que
           deixou de existir. @see backend/pick_protection.php */
        require_once __DIR__ . '/draft_swaps.php';
        $ano = draftAnoDasPicks($pdo, $seasonId);
        if ($ano > 0) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM picks
                                  WHERE season_year = ? AND round = '1'
                                    AND protection_resolvida_em IS NOT NULL");
            $st->execute([$ano]);
            $resolvidas = (int)$st->fetchColumn();
            if ($resolvidas > 0) {
                return $naoPode("$resolvidas proteção(ões) já foram resolvidas por esta ordem e mudaram dono de pick.", $sessao);
            }
        }

        return ['pode' => true, 'motivo' => '', 'sessao' => $sessao];
    } catch (Throwable $e) {
        error_log('[loteria/pode-refazer] ' . $e->getMessage());
        return $naoPode('Erro ao conferir: ' . $e->getMessage());
    }
}

/**
 * REFAZ O SORTEIO DA TEMPORADA.
 *
 * Guarda a ordem atual no histórico, apaga a travada e sorteia de novo — com
 * as bolinhas de HOJE, que é justamente o motivo de refazer: a urna da T5 da
 * ELITE rodou com 41 bolinhas porque Blues e Empire entraram com 2 em vez de
 * 1, e a correção dos grupos veio depois de a urna estar fechada.
 *
 * Também limpa a transmissão e a ordem já aplicada ao draft, pra cerimônia
 * recomeçar do zero e o mock voltar a dizer "projeção" até a nova sair.
 *
 * `$exigirDiferente` repete o sorteio se cair exatamente na ordem anterior:
 * refazer pra chegar na mesma lista não é refazer, é confundir quem assiste.
 *
 * @return array{ok:bool, erro:string, ordem_antiga:array, ordem_nova:array, tentativas:int}
 */
function loteriaRefazerSorteio(PDO $pdo, int $seasonId, string $motivo = '', bool $exigirDiferente = true): array
{
    $falha = fn(string $e) => ['ok' => false, 'erro' => $e, 'ordem_antiga' => [],
                               'ordem_nova' => [], 'tentativas' => 0];

    $check = loteriaPodeRefazer($pdo, $seasonId);
    if (!$check['pode']) return $falha($check['motivo']);
    $sessao = $check['sessao'];
    $liga   = strtoupper(trim((string)($sessao['league'] ?? '')));

    loteriaGarantirTravada($pdo);
    loteriaGarantirHistorico($pdo);

    $ordemAntiga = loteriaOrdemTravada($pdo, $seasonId) ?? [];

    try {
        // O draft_order de hoje vai junto do backup: é o que a ordem antiga
        // produziu depois de dono, swap e proteção — reconstruir isso na mão
        // depois seria impossível.
        $st = $pdo->prepare("SELECT round, pick_position, team_id, original_team_id, traded_from_team_id
                               FROM draft_order WHERE draft_session_id = ?
                              ORDER BY round, pick_position");
        $st->execute([(int)$sessao['id']]);
        $draftOrderAntigo = $st->fetchAll(PDO::FETCH_ASSOC);

        $pdo->prepare("INSERT INTO loteria_ordem_historico
                       (season_id, league, ordem, draft_order_json, motivo)
                       VALUES (?,?,?,?,?)")
            ->execute([$seasonId, $liga, json_encode($ordemAntiga),
                       json_encode($draftOrderAntigo), $motivo !== '' ? $motivo : null]);
    } catch (Throwable $e) {
        // Sem backup não se mexe: o registro da cerimônia antiga é a única
        // coisa aqui que não dá pra recriar.
        return $falha('Não deu pra guardar o backup da ordem atual: ' . $e->getMessage());
    }

    $tentativas = 0;
    $ordemNova = [];
    try {
        do {
            $tentativas++;
            $pdo->prepare("DELETE FROM loteria_ordem_travada WHERE season_id = ?")->execute([$seasonId]);
            loteriaTravarOrdem($pdo, $seasonId, $liga);
            $ordemNova = loteriaOrdemTravada($pdo, $seasonId) ?? [];
            if (!$ordemNova) return $falha('O sorteio não produziu ordem nenhuma — confira a classificação da temporada.');
            $igual = $ordemAntiga && $ordemNova === $ordemAntiga;
        } while ($exigirDiferente && $igual && $tentativas < 20);

        /* A CERIMÔNIA VOLTA AO COMEÇO.
           A transmissão guarda a ordem antiga e quais posições já saíram; a
           `draft_order` guarda a ordem antiga já aplicada. Deixando as duas,
           a tela da loteria continuaria revelando a lista velha e o mock do
           draft mostraria a ordem que acabou de ser descartada. */
        $pdo->prepare("DELETE FROM lottery_broadcast WHERE draft_session_id = ?")
            ->execute([(int)$sessao['id']]);
        $pdo->prepare("DELETE FROM draft_order WHERE draft_session_id = ?")
            ->execute([(int)$sessao['id']]);
        loteriaEsquecerAplicada($pdo, (int)$sessao['id']);

        return ['ok' => true, 'erro' => '', 'ordem_antiga' => $ordemAntiga,
                'ordem_nova' => $ordemNova, 'tentativas' => $tentativas];
    } catch (Throwable $e) {
        error_log('[loteria/refazer] ' . $e->getMessage());
        return $falha('Erro ao refazer: ' . $e->getMessage());
    }
}


/* ═════════════════════════════════════════════════════════════════════
 * A LOTERIA SEGUE A TABELA.
 *
 * Pedido do Marcos em 16/12/2026: "se mudar algo na ordem lá, mude na
 * loteria". A ordem sorteada mora em loteria_ordem_travada, mas ela só é
 * LIDA no momento da cerimônia: depois que a cerimônia publicou e revelou,
 * editar a tabela não mudava nada — a ELITE T16 tem hoje na tabela uma ordem
 * (Anchorage em 2º, Spiders em 4º) que não é a que foi para o draft
 * (Anchorage em 16º, Athens em 3º), e nada avisou.
 *
 * Agora a cerimônia anota QUAL ordem da tabela ela usou, na hora em que
 * publica (tabela nova, loteria_ordem_aplicada — a do jogo não se mexe). Toda
 * vez que alguém abre a loteria ou a transmissão, as duas são comparadas: se
 * a tabela mudou, a cerimônia antiga é desfeita do mesmo jeito que o Refazer
 * sorteio desfaz — backup no histórico, transmissão e draft_order apagados —
 * e a loteria volta a "a sortear". A próxima cerimônia lê a tabela nova.
 *
 * Só enquanto é seguro, com as MESMAS travas do Refazer (loteriaPodeRefazer):
 * draft em setup, nenhuma escolha feita, nenhuma proteção resolvida. Depois
 * disso a ordem já produziu efeito fora dela, e a tabela editada fica só
 * registrada como divergente.
 *
 * Não sorteia nada: a ordem nova é exatamente a que está na tabela. O piso
 * dos 3 piores e as travas antitanking continuam valendo por cima dela, como
 * em qualquer cerimônia.
 * ═════════════════════════════════════════════════════════════════════ */

function loteriaGarantirAplicada(PDO $pdo): void
{
    static $ok = false;
    if ($ok) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS loteria_ordem_aplicada (
            draft_session_id INT NOT NULL PRIMARY KEY,
            season_id INT NOT NULL,
            ordem TEXT NOT NULL,
            registrada_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $ok = true;
    } catch (Throwable $e) {
        error_log('[loteria/aplicada] esquema: ' . $e->getMessage());
    }
}

/** A cerimônia publicou: anota a ordem da tabela que ela usou. */
function loteriaRegistrarAplicada(PDO $pdo, int $draftSessionId): void
{
    if ($draftSessionId <= 0) return;
    try {
        loteriaGarantirAplicada($pdo);
        $st = $pdo->prepare("SELECT season_id FROM draft_sessions WHERE id = ?");
        $st->execute([$draftSessionId]);
        $seasonId = (int)($st->fetchColumn() ?: 0);
        $ordem = loteriaOrdemTravada($pdo, $seasonId);
        if (!$ordem) return;   // cerimônia sem urna travada (prévia antiga): nada a seguir
        $pdo->prepare("INSERT INTO loteria_ordem_aplicada (draft_session_id, season_id, ordem)
                       VALUES (?,?,?) ON DUPLICATE KEY UPDATE season_id = VALUES(season_id), ordem = VALUES(ordem)")
            ->execute([$draftSessionId, $seasonId, json_encode($ordem)]);
    } catch (Throwable $e) {
        error_log('[loteria/aplicada] registrar: ' . $e->getMessage());
    }
}

function loteriaEsquecerAplicada(PDO $pdo, int $draftSessionId): void
{
    try {
        loteriaGarantirAplicada($pdo);
        $pdo->prepare("DELETE FROM loteria_ordem_aplicada WHERE draft_session_id = ?")->execute([$draftSessionId]);
    } catch (Throwable $e) {
        error_log('[loteria/aplicada] esquecer: ' . $e->getMessage());
    }
}

/**
 * Se a tabela mudou desde a cerimônia, desfaz a cerimônia pra ela seguir.
 *
 * @return array{mudou:bool, bloqueado:string}  bloqueado = por que não pôde
 */
function loteriaSeguirTabela(PDO $pdo, int $draftSessionId): array
{
    $nada = ['mudou' => false, 'bloqueado' => ''];
    if ($draftSessionId <= 0) return $nada;
    try {
        loteriaGarantirAplicada($pdo);
        $st = $pdo->prepare("SELECT season_id, ordem FROM loteria_ordem_aplicada WHERE draft_session_id = ?");
        $st->execute([$draftSessionId]);
        $ap = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ap) return $nada;   // cerimônia ainda não publicada, ou de antes disto existir

        $seasonId = (int)$ap['season_id'];
        $usada = array_values(array_map('intval', json_decode((string)$ap['ordem'], true) ?: []));
        $agora = loteriaOrdemTravada($pdo, $seasonId);
        if (!$agora || $agora === $usada) return $nada;

        $check = loteriaPodeRefazer($pdo, $seasonId);
        if (!$check['pode']) return ['mudou' => false, 'bloqueado' => $check['motivo']];

        loteriaGarantirHistorico($pdo);
        $st = $pdo->prepare("SELECT round, pick_position, team_id, original_team_id, traded_from_team_id
                               FROM draft_order WHERE draft_session_id = ? ORDER BY round, pick_position");
        $st->execute([$draftSessionId]);
        $pdo->prepare("INSERT INTO loteria_ordem_historico (season_id, league, ordem, draft_order_json, motivo)
                       SELECT ?, league, ?, ?, ? FROM draft_sessions WHERE id = ?")
            ->execute([$seasonId, json_encode($usada), json_encode($st->fetchAll(PDO::FETCH_ASSOC)),
                       'ordem editada em loteria_ordem_travada depois da cerimônia: ' . json_encode($agora),
                       $draftSessionId]);

        $pdo->prepare("DELETE FROM lottery_broadcast WHERE draft_session_id = ?")->execute([$draftSessionId]);
        $pdo->prepare("DELETE FROM draft_order WHERE draft_session_id = ?")->execute([$draftSessionId]);
        loteriaEsquecerAplicada($pdo, $draftSessionId);
        return ['mudou' => true, 'bloqueado' => ''];
    } catch (Throwable $e) {
        error_log('[loteria/seguir-tabela] ' . $e->getMessage());
        return $nada;
    }
}
