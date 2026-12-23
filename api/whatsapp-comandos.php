<?php
/**
 * Os comandos que o bot responde no grupo.
 *
 * Separado do webhook de propósito: aqui não há nada de HTTP, só PDO entrando e
 * texto saindo. Dá pra testar cada comando pela linha de comando sem simular
 * requisição nenhuma.
 *
 * Todo comando devolve string (a resposta) ou null (não é comando meu — fica
 * quieto, porque o grupo é de gente conversando e bot que responde "comando
 * inválido" a cada barra vira ruído).
 */

require_once __DIR__ . '/../backend/salary_cap.php';
require_once __DIR__ . '/../backend/helpers.php';   // CAP_TOP_N
require_once __DIR__ . '/../backend/pick_protection.php';   // condicao da pick
require_once __DIR__ . '/../backend/draft_swaps.php';       // draftAnoDasPicks()
require_once __DIR__ . '/../backend/playoff_series.php';
require_once __DIR__ . '/../backend/tatica_posicoes.php';      // lugar do titular na quadra
require_once __DIR__ . '/../backend/power_elenco.php';   // a nota do jogador alem do OVR

/**
 * O /duvida, A MENÇÃO E A CONVERSA — DESLIGADOS.
 *
 * Decisão do dono da liga em 19/10/2026, confirmada em 20/10: "o /duvida e o
 * @ não funcionam, e nem o continuar a conversa; tire eles de qualquer
 * lugar". O bot deixou de conversar e passou a só responder comando.
 *
 * As três portas que sumiram:
 *
 *   1. /duvida e /duvidas digitados — aqui embaixo, no switch, viram
 *      silêncio (o mesmo de um comando que não existe).
 *   2. marcar o bot (@) e responder uma mensagem dele — no webhook, onde os
 *      dois viravam /duvida. Agora a conversa do grupo passa direto.
 *   3. o modo professor no privado, que era /duvida com outro nome.
 *
 * NADA FOI APAGADO: wcDuvida, duvida_professor, edital_ia e as memórias
 * continuam inteiros. Religar é trocar este false por true — as três portas
 * leem daqui, e por isso a chave mora neste arquivo e não no webhook.
 */
const WC_DUVIDA_LIGADA = false;

/**
 * QUANTOS COMANDOS CADA UM PODE MANDAR POR DIA NO PRIVADO.
 *
 * O privado atendia só /leilao e o modo professor. Liberado pra todos os
 * comandos em 20/10/2026, com teto por pessoa e por dia.
 *
 * O teto existe pelo número do WhatsApp, não pelo servidor: o bot fala por
 * uma conta comum pareada (Evolution/Baileys, ver bot/VPS.md), e o que marca
 * uma conta dessas como spam é a quantidade de CONVERSAS PRIVADAS DISTINTAS,
 * não o total de mensagens. Hoje são ~877 comandos por dia concentrados em
 * poucos grupos; com 120 GMs cadastrados, 20 por dia é um teto de 2.400
 * espalhados por até 120 conversas. O limite é o que separa isso de um
 * número sem teto nenhum.
 */
const WC_PRIVADO_LIMITE_DIA = 20;

/**
 * A liga de quem mandou a mensagem, pelo telefone — ou null.
 *
 * No grupo, a liga é a do grupo: no Chat Off da NEXT, /tabela sem argumento
 * responde a NEXT. No privado não existe essa pista, e a do cadastro é a
 * melhor que há. GM com time em duas ligas devolve null de propósito: aí o
 * próprio comando pede a liga, em vez de escolher uma e responder a errada.
 */
function wcLigaDeQuemPerguntou(PDO $pdo, string $deQuem): ?string
{
    $digitos = preg_replace('/\D+/', '', explode('@', $deQuem)[0] ?? '');
    if (strlen($digitos) < 8) return null;
    $times = wcAcharPeloTelefone(wcGmsComTelefone($pdo), $digitos);
    $ligas = array_values(array_unique(array_map(
        fn($t) => strtoupper((string)($t['league'] ?? '')), $times)));
    return count($ligas) === 1 && $ligas[0] !== '' ? $ligas[0] : null;
}

/**
 * CONSULTA NO PRIVADO É SÓ DA ELITE — pedido do dono da liga em 23/12/2026.
 *
 * /jogador, /time, /comparar e qualquer outro comando que só lê ficam, no
 * privado, pra quem tem time na ELITE. No grupo nada muda, em liga nenhuma.
 *
 * Esta é a lista do que os DEMAIS continuam podendo no privado: os comandos em
 * que a pessoa FAZ algo do próprio time. É lista do que PODE, e não do que não
 * pode, pra comando de consulta novo já nascer fechado. /leilao e /oferta não
 * estão aqui porque o webhook os atende antes.
 */
const WC_PRIVADO_TODAS_LIGAS = [
    'aceitar', 'recusar',
    'atualizarelenco', 'atualizar-elenco', 'elencofoto', 'ok', 'confirmar', 'cancelar',
    'escala', 'verescala', 'sair',
];

/** Quantas vezes por dia o bot explica a regra acima antes de só ficar quieto. */
const WC_PRIVADO_AVISOS_DIA = 3;

/** Pode usar este comando no privado? Basta UM time na ELITE. */
function wcPodeNoPrivado(PDO $pdo, string $deQuem, string $comando): bool
{
    if (in_array(mb_strtolower(ltrim($comando, '/')), WC_PRIVADO_TODAS_LIGAS, true)) return true;
    $digitos = preg_replace('/\D+/', '', explode('@', $deQuem)[0] ?? '');
    if (strlen($digitos) < 8) return false;
    foreach (wcAcharPeloTelefone(wcGmsComTelefone($pdo), $digitos) as $t) {
        if (strtoupper((string)($t['league'] ?? '')) === 'ELITE') return true;
    }
    return false;
}

/** O que o GM das outras ligas lê ao tentar uma consulta (ou /ajuda) no privado. */
function wcAvisoPrivadoElite(): string
{
    return "🔒 *Consulta no privado é exclusiva da ELITE.*\n\n"
         . "Por aqui você continua usando:\n"
         . "• */leilao* e */oferta*\n"
         . "• */aceitar* e */recusar*\n"
         . "• */atualizarelenco*\n"
         . "• */escala*, */verescala* e */sair*\n\n"
         . "_As consultas (/jogador, /time, /ranking...) seguem liberadas no grupo da sua liga._";
}

/** Quem mandou tem cadastro de GM? (o privado só atende quem tem). */
function wcEhGmCadastrado(PDO $pdo, string $deQuem): bool
{
    $digitos = preg_replace('/\D+/', '', explode('@', $deQuem)[0] ?? '');
    if (strlen($digitos) < 8) return false;
    return (bool)wcAcharPeloTelefone(wcGmsComTelefone($pdo), $digitos);
}

/**
 * Nome de exibição do time: "Cidade Nome", como o resto do app monta.
 *
 * Não é cidade + mascot: são campos diferentes e, quando divergem, o mascot
 * dá o nome errado. Aceita team_name pra quando a consulta precisou apelidar
 * a coluna (JOIN com players, que também tem `name`).
 */
function wcNomeDoTime(array $t): string
{
    $nome = trim((string)($t['team_name'] ?? $t['name'] ?? ''));
    $composto = trim(trim((string)($t['city'] ?? '')) . ' ' . $nome);
    return $composto !== '' ? $composto : ($nome !== '' ? $nome : '?');
}

/**
 * As dez skills, na ordem em que fazem sentido ler: ataque, defesa, resto.
 * Rótulo curto de propósito — no WhatsApp cada linha conta.
 */
const WC_SKILLS = [
    'skill_in'     => 'Garrafão',
    'skill_mid'    => 'Média',
    'skill_3pt'    => '3 pontos',
    'skill_post_d' => 'Def. poste',
    'skill_per_d'  => 'Def. perím.',
    'skill_play'   => 'Passe',
    'skill_reb'    => 'Rebote',
    'skill_athl'   => 'Atletismo',
    'skill_iq'     => 'QI de jogo',
    'skill_pot'    => 'Potencial',
];

/** Nota em número, pra dar pra comparar letra com letra. Mesma escala do site. */
function wcNotaSkill($v): ?float
{
    if ($v === null || $v === '' || $v === '-') return null;
    if (is_numeric($v)) return (float)$v;
    $tabela = ['A+'=>95,'A'=>90,'A-'=>85,'B+'=>80,'B'=>75,'B-'=>70,
               'C+'=>65,'C'=>60,'C-'=>55,'D+'=>50,'D'=>45,'D-'=>40,'F'=>30];
    return $tabela[strtoupper(trim((string)$v))] ?? null;
}

/**
 * Skills do jogador, já resolvidas.
 *
 * A coluna skill_* manda; o JSON player_skill_grades é o retrato antigo e só
 * vale onde a coluna está vazia. Mesma regra do statsjogadores.php e do
 * player.php — se eu lesse só uma das fontes, jogador cadastrado pelo caminho
 * antigo apareceria sem skill nenhuma.
 *
 * Devolve [rótulo => valor], só com as preenchidas.
 */
function wcSkillsDoJogador(array $p): array
{
    $json = [];
    if (!empty($p['player_skill_grades'])) {
        $d = json_decode((string)$p['player_skill_grades'], true);
        if (is_array($d)) $json = $d;
    }
    // As chaves do JSON não são iguais às das colunas.
    $doJson = ['skill_in'=>'in','skill_mid'=>'mid','skill_3pt'=>'pt3','skill_post_d'=>'post_d',
               'skill_per_d'=>'per_d','skill_play'=>'play','skill_reb'=>'reb','skill_athl'=>'athl',
               'skill_iq'=>'iq','skill_pot'=>'pot'];

    $out = [];
    foreach (WC_SKILLS as $col => $rotulo) {
        $v = $p[$col] ?? null;
        if ($v === null || $v === '' || $v === '-') $v = $json[$doJson[$col]] ?? null;
        if ($v === null || $v === '' || $v === '-') continue;
        $out[$rotulo] = $v;
    }
    return $out;
}

/** Trecho do SELECT com as colunas de skill — usado em mais de uma consulta. */
function wcColunasSkill(string $alias = 'p'): string
{
    return $alias . '.player_skill_grades, '
         . implode(', ', array_map(fn($c) => $alias . '.' . $c, array_keys(WC_SKILLS)));
}

/**
 * Números da temporada mais recente em que o jogador teve lançamento.
 *
 * Não fixo na temporada "atual" de propósito: quem não jogou ainda apareceria
 * zerado, e mostrar o último ano que ele tem é mais útil que mostrar nada.
 * O retorno diz de qual temporada é, pra ninguém confundir.
 */
function wcStatsDoJogador(PDO $pdo, int $playerId): ?array
{
    try {
        $st = $pdo->prepare("
            SELECT ps.season_number, ps.games, ps.min_pg, ps.pts_pg, ps.reb_pg,
                   ps.ast_pg, ps.stl_pg, ps.blk_pg, ps.fg_pct
            FROM player_season_stats ps
            WHERE ps.player_id = ? AND ps.games > 0
            ORDER BY ps.season_number DESC, ps.id DESC
            LIMIT 1
        ");
        $st->execute([$playerId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        error_log('[whatsapp-cmd] stats: ' . $e->getMessage());
        return null;
    }
}

/** Número curto pro WhatsApp: 24.1 vira "24,1" e 7.0 vira "7". */
function wcNum($v): string
{
    $n = (float)$v;
    return $n == floor($n) ? (string)(int)$n : number_format($n, 1, ',', '');
}

/** Coluna de OVR — o banco antigo usava 'overall'. */
function wcColunaOvr(PDO $pdo): string
{
    static $col = null;
    if ($col === null) {
        $st = $pdo->query("SHOW COLUMNS FROM players LIKE 'ovr'");
        $col = ($st && $st->rowCount() > 0) ? 'ovr' : 'overall';
    }
    return $col;
}

/** A liga cobra folha em dinheiro (ELITE hoje) ou soma de OVR? */
function wcLigaEmSalario(PDO $pdo, string $league): bool
{
    $st = $pdo->prepare("SELECT cap_mode FROM league_settings WHERE league = ?");
    $st->execute([$league]);
    return (($st->fetchColumn() ?: 'ovr_sum') === 'salary');
}

/**
 * CAP das ligas que não usam dinheiro (RISE, NEXT, ROOKIE): a soma dos
 * CAP_TOP_N maiores OVR do elenco contra a faixa da liga.
 *
 * O cálculo é o de backend/helpers.php, o mesmo que o dashboard mostra — não
 * uma segunda versão da regra aqui.
 */
function wcCapPorOvr(PDO $pdo, array $t): array
{
    $soma = topOvrCap($pdo, (int)$t['id']);

    $min = 0; $maxBase = 0;
    try {
        $st = $pdo->prepare('SELECT cap_min, cap_max FROM league_settings WHERE league = ?');
        $st->execute([(string)$t['league']]);
        if ($linha = $st->fetch(PDO::FETCH_ASSOC)) {
            $min = (int)($linha['cap_min'] ?? 0);
            $maxBase = (int)($linha['cap_max'] ?? 0);
        }
    } catch (Throwable $e) {
        error_log('[wcCapPorOvr] ' . $e->getMessage());
    }

    // O teto que vale é o da liga mais o bônus de jogador restrito — é o que
    // o app mostra, e faixa diferente entre bot e app é briga na certa.
    $max = $maxBase > 0 ? $maxBase + restrictedCapBonus($pdo, (int)$t['id']) : 0;

    return ['soma' => $soma, 'min' => $min, 'max' => $max];
}

/** A linha de CAP por OVR, do jeito que entra no /time. */
function wcLinhaCapOvr(array $c): string
{
    // Sem faixa configurada na liga, mostra só a soma.
    return "CAP: *{$c['soma']}*"
        . ($c['max'] > 0 ? " ({$c['min']}–{$c['max']})" : '') . "\n";
}

/**
 * Acha o time pelo que a pessoa digitou. Ela vai escrever "Lakers", não
 * "Los Angeles Lakers" — então aceito o pedaço no meio da palavra.
 *
 * Procuro no nome completo ("Cidade Nome", que é como o time aparece) e também
 * no mascot: ele não é usado pra exibir, mas alguém pode digitar por ele.
 */
function wcAcharTimes(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): array
{
    $like = '%' . $termo . '%';
    $ordem = wcOrdemLiga($ligaDoGrupo);
    $st = $pdo->prepare("
        SELECT t.id, t.name, t.city, t.mascot, t.league, t.conference, u.name AS gm
        FROM teams t
        LEFT JOIN users u ON u.id = t.user_id
        WHERE t.name LIKE ? OR t.city LIKE ? OR t.mascot LIKE ?
           OR CONCAT(t.city, ' ', t.name) LIKE ?
        ORDER BY {$ordem}, t.city
        LIMIT 6
    ");
    $st->execute([$like, $like, $like, $like]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Resolve o termo pra UM time. Se der ambíguo, devolve a lista pra pessoa
 * escolher em vez de chutar o primeiro — chutar é pior que perguntar.
 * Retorna [time|null, mensagemDeErro|null].
 */
function wcResolverTime(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): array
{
    $times = wcAcharTimes($pdo, $termo, $ligaDoGrupo);
    if (!$times) {
        return [null, "Não achei time com \"{$termo}\"."];
    }

    // Mesmo apelido em duas divisões não é ambiguidade de verdade: no Chat Off
    // Geral vale a ELITE, no grupo de uma liga vale a liga dele.
    $times = wcSoDaLiga($times, $ligaDoGrupo);
    if (count($times) > 1) {
        // Match exato desempata: quem digitou "Heat" quer o Heat, mesmo que
        // exista um "Heaters" na lista.
        $exatos = array_values(array_filter($times, function ($t) use ($termo) {
            $alvo = mb_strtolower($termo);
            return mb_strtolower((string)$t['mascot']) === $alvo
                || mb_strtolower((string)$t['city']) === $alvo
                || mb_strtolower((string)$t['name']) === $alvo
                || mb_strtolower(wcNomeDoTime($t)) === $alvo;
        }));
        if (count($exatos) === 1) return [$exatos[0], null];

        $lista = implode("\n", array_map(fn($t) => '• ' . wcNomeDoTime($t) . ' (' . $t['league'] . ')', $times));
        return [null, "Achei mais de um com \"{$termo}\":\n{$lista}\n\nSeja mais específico."];
    }
    return [$times[0], null];
}

/** Temporada ativa da liga (a que está rolando), pra classificação. */
/**
 * A temporada corrente da liga — a da SPRINT ATIVA.
 *
 * Ordenava por season_number, e isso quebrava toda vez que uma edição nova
 * começava: a edição anterior tinha ido até a temporada 20, a nova começa na
 * 1, e "maior número" devolvia a 20 — uma temporada de um ciclo encerrado. O
 * bot então respondia "a ELITE ainda não tem jogos na temporada 20" enquanto
 * a liga jogava a temporada 1.
 *
 * A ordem certa é por `id`: temporada criada depois tem id maior, sempre, e
 * é assim que o admin resolve a mesma pergunta (case 'current_season'). O
 * status entra só pra preferir uma temporada em aberto quando ela existe.
 */
function wcTemporadaAtiva(PDO $pdo, string $league): ?array
{
    // 1) Em aberto, dentro da edição ativa. É a resposta certa quase sempre.
    $st = $pdo->prepare("SELECT s.id, s.season_number, s.status, sp.sprint_number
                           FROM seasons s
                           JOIN sprints sp ON sp.id = s.sprint_id
                          WHERE s.league = ? AND sp.status = 'active'
                            AND (s.status IS NULL OR s.status <> 'completed')
                       ORDER BY s.id DESC LIMIT 1");
    $st->execute([$league]);
    if ($s = $st->fetch(PDO::FETCH_ASSOC)) return $s;

    // 2) A última da edição ativa, mesmo já encerrada — entre o fim de uma
    //    temporada e a criação da seguinte não há nenhuma "em aberto".
    $st = $pdo->prepare("SELECT s.id, s.season_number, s.status, sp.sprint_number
                           FROM seasons s
                           JOIN sprints sp ON sp.id = s.sprint_id
                          WHERE s.league = ? AND sp.status = 'active'
                       ORDER BY s.id DESC LIMIT 1");
    $st->execute([$league]);
    if ($s = $st->fetch(PDO::FETCH_ASSOC)) return $s;

    // 3) Sem edição ativa (liga recém-criada, ou sprint fechada e a próxima
    //    ainda não aberta): a última temporada que existe, por id.
    $st = $pdo->prepare("SELECT id, season_number, status FROM seasons
                          WHERE league = ? ORDER BY id DESC LIMIT 1");
    $st->execute([$league]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Normaliza o nome da liga que a pessoa digitou. */
/** As ligas na ordem das divisões: ELITE é a 1ª, ROOKIE é a 4ª. */
const WC_DIVISOES = ['ELITE', 'NEXT', 'RISE', 'ROOKIE'];

/**
 * A liga que desempata quando o mesmo nome existe em mais de uma.
 *
 * O grupo de cada liga já traz a sua. O Chat Off Geral não tem liga amarrada,
 * e a ROOKIE reaproveita os mesmos jogadores da ELITE — então "/jogador
 * lebron" lá respondia "Achei 2 com lebron" toda vez, e a resposta útil nunca
 * chegava. Sem liga do grupo, vale a ELITE: é a primeira divisão.
 */
function wcLigaPreferida(?string $ligaDoGrupo): string
{
    $l = strtoupper(trim((string)$ligaDoGrupo));
    return in_array($l, WC_DIVISOES, true) ? $l : 'ELITE';
}

/** ORDER BY que põe a liga preferida na frente, depois a ordem das divisões. */
function wcOrdemLiga(?string $ligaDoGrupo, string $alias = 't'): string
{
    $pref  = wcLigaPreferida($ligaDoGrupo);
    $ordem = array_merge([$pref], array_values(array_diff(WC_DIVISOES, [$pref])));
    return "FIELD({$alias}.league,'" . implode("','", $ordem) . "')";
}

/**
 * Fica só com os achados da divisão mais alta em que o nome aparece.
 *
 * A ordem é: a liga do grupo primeiro, depois ELITE, NEXT, RISE e ROOKIE —
 * que é a ordem das divisões. Então no Chat Off Geral um nome que existe na
 * ELITE e na ROOKIE resolve pra ELITE; um que existe só na NEXT e na RISE
 * resolve pra NEXT; e a ROOKIE só ganha quando é a única que tem.
 *
 * Nada é escondido de propósito: se a divisão escolhida não tem ninguém, a
 * busca continua descendo. Quem chama avisa em uma linha o que ficou de fora.
 */
function wcSoDaLiga(array $linhas, ?string $ligaDoGrupo): array
{
    $pref  = wcLigaPreferida($ligaDoGrupo);
    $ordem = array_merge([$pref], array_values(array_diff(WC_DIVISOES, [$pref])));

    foreach ($ordem as $div) {
        $daLiga = array_values(array_filter($linhas, fn($l) => ($l['league'] ?? '') === $div));
        if ($daLiga) return $daLiga;
    }
    // Nenhuma divisão conhecida: devolve como veio em vez de zerar a busca.
    return $linhas;
}
/* O RODAPÉ "Este é o da ELITE. Na ROOKIE ele é 61 OVR" SAIU em 16/10/2026,
   a pedido do Marcos. Ele existia porque a ficha mostra UMA cópia do jogador,
   a da liga que ganhou o desempate, e quem atualizava o jogador na NEXT e
   perguntava num grupo sem liga recebia a cópia da ELITE achando que o bot
   não tinha visto a atualização. A linha avisava, mas aparecia em toda
   consulta a um dos 340 nomes que existem em mais de uma liga — e nos grupos
   que TÊM liga registrada, que são a maioria, ela respondia uma dúvida que
   ninguém tinha. Se a confusão voltar, o caminho é avisar só no grupo sem
   liga, não em todo mundo. */

function wcNormalizarLiga(string $termo): ?string
{
    $t = mb_strtoupper(trim($termo));
    foreach (['ELITE', 'NEXT', 'RISE', 'ROOKIE'] as $liga) {
        if ($t === $liga || str_starts_with($liga, $t)) return $liga;
    }
    return null;
}

// ─────────────────────────────────────────────────────────────────────────
// Comandos
// ─────────────────────────────────────────────────────────────────────────

/**
 * /duvida — "como funciona isso?"
 *
 * O antecessor era /edital e tinha o PDF como assunto: sem argumento, listava
 * os capítulos; a resposta citava artigo. Só que a dúvida que chega no grupo é
 * "como funciona a 2ª rodada do draft", "como funciona a pontuação" — pergunta
 * sobre o APP, e o PDF nem sempre sabe. Pior: punição, pontuação e limites
 * mudaram no app e o edital ficou pra trás.
 *
 * Agora a base é o app e o guia, com o edital de reserva (ver
 * editalIaPerguntarGemini). O nome velho continua funcionando — a liga passou
 * meses aprendendo /edital, e tirar isso do dia pra noite custaria mais do que
 * ganharia.
 *
 * A busca por número de artigo fica: quem quer o Art. 41 quer o texto do
 * artigo, e nenhum modelo entrega isso melhor que o próprio artigo.
 */
/**
 * QUEM MANDOU A MENSAGEM, quando dá pra saber — e null quando não dá.
 *
 * É a mesma identificação pelo telefone que o /meutime e o /meucap usam, mas
 * aqui ela NÃO pode virar erro: os "meus" existem pra falar do time de quem
 * digitou e sem o número não têm o que responder; o /duvida responde a pergunta
 * do mesmo jeito, só que sem chamar a pessoa pelo nome.
 *
 * Por isso a mensagem de erro do wcTimeDeQuemPerguntou é descartada aqui, e não
 * repassada: "não achei seu cadastro pelo telefone" no meio de uma dúvida sobre
 * regra do draft não ajuda ninguém — a pessoa não pediu pra ser reconhecida.
 */
function wcQuemPerguntou(PDO $pdo, string $deQuem, ?string $ligaDoGrupo): ?array
{
    [$t, $_erro] = wcTimeDeQuemPerguntou($pdo, $deQuem, $ligaDoGrupo);
    if (!$t) return null;

    $gm = trim((string)($t['gm'] ?? ''));
    if ($gm === '') return null;

    return [
        'nome'      => $gm,
        // O primeiro nome é como o grupo chama: "Marcos", não "Marcos Medeiros".
        'primeiro'  => preg_split('/\s+/', $gm)[0],
        'time'      => wcNomeDoTime($t),
        'liga'      => (string)($t['league'] ?? ''),
        'team_id'   => (int)($t['id'] ?? 0),
    ];
}

function wcDuvida(PDO $pdo, string $arg, ?string $ligaDoGrupo, string $deQuem = '',
                  string $grupoJid = '', string $gatilho = 'comando'): string
{
    require_once __DIR__ . '/../backend/edital_texto.php';

    $liga = strtoupper((string)($ligaDoGrupo ?? '')) ?: 'ELITE';
    $arg  = trim($arg);

    $partes = preg_split('/\s+/', $arg, 2);
    if (count($partes) === 2 && ($forcada = wcNormalizarLiga($partes[0])) !== null) {
        $liga = $forcada;
        $arg  = trim($partes[1]);
    }

    // Sem pergunta: o que dá pra perguntar. O índice de capítulos saiu — ele
    // respondia "o que tem no PDF", e a pessoa que digita /duvida sem nada não
    // quer um sumário, quer um exemplo pra copiar.
    if ($arg === '') {
        return implode("\n", [
            "💬 *DÚVIDAS DA {$liga}*",
            '',
            'Pergunta em português mesmo, junto do comando:',
            '',
            '/duvida como funciona a 2ª rodada do draft',
            '/duvida como funciona a pontuação',
            '/duvida o que acontece se eu passar do cap',
            '/duvida como eu dispenso um jogador',
            '/duvida como funciona o leilão',
            '',
            '_Respondo com o que está no app agora, no guia e no edital._',
            '_Pra ler um artigo específico: */duvida 41*._',
        ]);
    }

    /* Número puro continua sendo pedido de artigo, e não passa por modelo
       nenhum: o texto do artigo é a melhor resposta possível pra ele. */
    if (preg_match('/^art\.?\s*(\d{1,3})$|^(\d{1,3})$/iu', $arg, $m)) {
        return wcEditalArtigo($pdo, $liga, (int)($m[1] ?: $m[2]));
    }

    require_once __DIR__ . '/../backend/edital_ia.php';
    if (!editalIaLigada()) {
        return "💬 Ainda não dá pra perguntar em texto livre por aqui.\n"
             . "O guia completo está em fbabrasil.com.br/guia.php.";
    }

    $quem = $deQuem !== '' ? wcQuemPerguntou($pdo, $deQuem, $ligaDoGrupo) : null;

    // "@5531971356427" vira "Bruno Coelho (Oakland Blue Foxes)" ANTES de o
    // modelo ver a pergunta. Marcar alguém no WhatsApp manda só o número, e
    // sem isto o bot guardava apelido no assunto "@5531971356427".
    $arg = wcTrocarMencoes($pdo, $arg, $citados);

    /* A CONVERSA DE ANTES. Só quando dá pra saber de quem: o fio é por pessoa
       dentro do grupo, e sem remetente não há fio nenhum — juntar todo mundo
       faria o "e o segundo?" de um cair na pergunta do outro. */
    require_once __DIR__ . '/../backend/duvida_conversas.php';
    $historico = ($deQuem !== '' && $grupoJid !== '')
        ? duvidaConversaHistorico($pdo, $grupoJid, $deQuem)
        : [];

    $r = editalIaPerguntar($pdo, $liga, $arg, $quem, $citados, $historico);
    if (!$r['ok']) return '💬 ' . $r['erro'];

    /* Guarda a pergunta JUNTO da resposta — a pergunta com as menções já
       resolvidas, que é a que o modelo leu. Serve pra duas coisas ao mesmo
       tempo: auditar "o bot errou" (antes só existia a resposta, e não dava
       pra saber o que tinham perguntado) e ser a memória da próxima. */
    if ($grupoJid !== '') {
        // Depois da espera pelo modelo, a conexão pode não existir mais.
        require_once __DIR__ . '/../backend/db.php';
        $pdo = dbRevive($pdo);
        duvidaConversaGravar($pdo, $liga, $grupoJid, $deQuem,
                             $quem['nome'] ?? null, $arg, $r['resposta'], $gatilho);
    }

    return '💬 ' . $r['resposta'];
}

/**
 * /edital — a regra do edital da liga do grupo, seca, só o que foi perguntado.
 * Número puro continua trazendo o artigo inteiro, sem modelo nenhum.
 */
function wcEdital(PDO $pdo, string $arg, ?string $ligaDoGrupo): string
{
    require_once __DIR__ . '/../backend/edital_texto.php';
    $liga = strtoupper((string)($ligaDoGrupo ?? '')) ?: 'ELITE';
    $arg  = trim($arg);

    if ($arg === '') {
        return "📕 *EDITAL DA {$liga}*\n\n"
             . "Pergunta junto do comando, e eu respondo com o que está no edital:\n\n"
             . "/edital o que acontece se ficar abaixo do cap\n"
             . "/edital quantas trocas posso fazer por temporada\n"
             . "/edital 26 _(o artigo inteiro)_";
    }
    if (preg_match('/^art\.?\s*(\d{1,3})$|^(\d{1,3})$/iu', $arg, $m)) {
        return wcEditalArtigo($pdo, $liga, (int)($m[1] ?: $m[2]));
    }

    require_once __DIR__ . '/../backend/edital_seco.php';
    $r = editalSecoPerguntar($pdo, $liga, $arg);
    return '📕 ' . ($r['ok'] ? $r['resposta'] : $r['erro']);
}

/**
 * O texto de um artigo do edital, pelo número.
 *
 * Estava dentro do /edital e saiu pra função própria quando o comando virou
 * /duvida: ali ele era o caminho principal, aqui é o atalho de quem já sabe o
 * número — e o resto da função não tem mais nada a ver com ele.
 */
function wcEditalArtigo(PDO $pdo, string $liga, int $num): string
{
    $texto = editalTexto($pdo, $liga);
    if ($texto === null) return "📕 A *{$liga}* não tem edital cadastrado no site.";

    $emprestado = (editalTextoProprio($pdo, $liga) === null)
        ? (EDITAL_HERDA_DE[$liga] ?? null) : null;
    $rodape = $emprestado
        ? "\n\n_A {$liga} não tem edital próprio: isto é o edital da {$emprestado}, que responde por ela._"
        : '';

    /* TODAS as ocorrências, não a primeira.
       O edital da ELITE usa o mesmo número duas vezes em oito artigos: o 71,
       por exemplo, é uma regra de janela de mercado num capítulo e uma regra de
       punição em outro. Parando na primeira, a segunda regra não existia pra
       quem pergunta pelo bot — e é a que fala de perder pick. */
    $achados = [];
    foreach (editalArtigos($texto) as $a) {
        if ($a['num'] === $num) $achados[] = $a;
    }
    if (!$achados) return "Não achei o Art. {$num} no edital da {$liga}.";

    // Com mais de um, cada um fica menor pra mensagem não virar um muro.
    $limite = count($achados) > 1 ? 900 : 1200;
    $partes = [];
    foreach ($achados as $i => $a) {
        $corpo = mb_substr($a['texto'], 0, $limite);
        $cab = editalTituloLegivel($a['capitulo']);
        if (count($achados) > 1) $cab = '*' . ($i + 1) . ' de ' . count($achados) . '* · ' . $cab;
        $partes[] = $cab . "\n\n" . $corpo . (mb_strlen($a['texto']) > $limite ? "\n_(cortado)_" : '');
    }

    $aviso = count($achados) > 1
        ? "\n_O edital da {$liga} tem " . count($achados) . " artigos com o número {$num}, "
          . "em capítulos diferentes. Os dois valem._"
        : '';

    return "📕 *EDITAL DA {$liga}*{$aviso}\n\n" . implode("\n\n———\n\n", $partes) . $rodape;
}

function wcAjuda(): string
{
    return "*Comandos da FBA*\n\n"
        . "*Consulta*\n"
        . "/jogador _nome_ — time, idade, OVR e salário\n"
        . "/historico _nome_ — a carreira dele, temporada por temporada\n"
        . "/comparar _um_ x _outro_ — jogadores lado a lado\n"
        // /comparartime continua funcionando, mas fica FORA da lista: e de
        // nicho, e cada linha a mais aqui custa atencao de quem so quer o basico.
        . "/confronto _um_ x _outro_ — o duelo entre dois times, com palpite\n"
        . "/time _nome_ — quinteto, banco, folha e posição\n"
        . "/cap _time_ — folha e espaço no cap\n"
        . "/cap+ — quem está dando Cap Flex na ELITE e quanto\n"
        . "/picks _time_ — picks que o time tem
"
        . "/tblock _time_ — quem o time pôs no trade block

"
        . "/tblock _PG_ — os PG de 78+ no trade block da liga (conta a secundária)\n"
        . "*Seu time* _(pelo seu número, sem digitar o nome)_\n"
        . "/meutime — seu elenco\n"
        . "/meucap — sua folha e o espaço no cap\n"
        . "/meuopta — as chances do seu time na edição: campeão, subir e cair\n"
        . "/minhaspicks — as picks que você tem\n"
        . "/meutblock — seu trade block
"
        . "/minhastrades — suas 3 últimas trocas\n"
        . "/meufantasy — seu time no Fantasy FBA\n"
        . "/atualizarelenco _letras_ ou _stats_ — manda o print do jogo com isso na legenda e eu atualizo o elenco (só ELITE; você confirma com /ok)\n\n"
        . "*Liga*\n"
        . "/ranking _liga_ — a pontuação do ciclo, do 1º ao último\n"
        . "/rankingsprint _liga_ — a sprint em andamento e as já decididas\n"
        . "/tabela _liga_ — a classificação da última temporada lançada\n"
        . "/playoffs — o chaveamento, como está agora\n"
        . "/temporada _nº_ _liga_ — resumo da temporada: campeão, prêmios, seeds e pick 1\n"
        . "/power — a previsão de onde cada time termina na liga\n"
        . "/power _time_ — a ficha do time: nota de cada pedaço e onde ele está em cada um\n"
        . "/powerc — o power ranking por conferência\n"
        . "/divisoes — as seis divisões da ELITE e a força de cada uma\n"
        . "/atualizados — quem está devendo stats ou letras do elenco\n"
        . "/opta — as chances da edição: campeão, subir e cair\n"
        . "/opta _time_ — a ficha daquele time: onde ele está em cada corrida\n"
        . "/trocas _ou /trades_ — as últimas trocas aprovadas (aceita _time_ ou _liga_)\n"
        // Este entra no /ajuda (a escala não entrou): o jogo da semana é da
        // liga inteira e qualquer time pode disputar, então é assunto de
        // quem lê esta lista.
        . "/jogosemana — o jogo da semana e o lance pra tomar a vaga\n"
        . "/escaleai — o fantasy da NBA: líderes do dia, da semana e o geral\n"
        . "/loteria — quem entra na loteria do draft e a chance de cada grupo\n"
        // Ao lado da loteria porque é a pergunta seguinte: sorteada a ordem,
        // o que se quer saber é de quem é a vez e quem já saiu.
        . "/draft — a ordem do draft e as escolhas (use */draft 2* pra 2ª rodada)\n"
        . "/pontuacao — quanto vale cada conquista na temporada\n"
        // Entra na lista porque é a dúvida que mais volta no grupo, e a única
        // que hoje só se tira abrindo o PDF no celular.
        // Fora da lista enquanto estiver desligado: anunciar comando que
        // não responde é pior que não anunciar. @see WC_DUVIDA_LIGADA
        . (WC_DUVIDA_LIGADA ? "/duvida _sua pergunta_ — como funciona qualquer coisa do app e da liga\n" : "")
        . "/edital _pergunta_ — só o que o edital da liga diz, direto e com o artigo\n"
        . "/apostas — a parcial das apostas abertas\n"
        . "/apostasresultado — as últimas 10 apostas pagas\n"
        // Ao lado das apostas da organização porque é a mesma pergunta vista
        // do outro lado: ali a liga é a casa, aqui é um GM qualquer.
        . "/eventos — os eventos abertos e as odds (aceita a _categoria_)\n"
        . "/fantasy _nome do time_ — o time de alguém no Fantasy FBA\n"
        . "/fantasyescalados — os 10 mais escalados da rodada\n"
        . "/fantasypontos — os 10 que mais pontuaram na rodada\n"
        . "/fantasyrodada — os times que mais e menos pontuaram na rodada\n"
        . "/fantasyliga _liga_ — a tabela do Fantasy (sem liga, a geral)\n"
        // A escala NÃO entra aqui, nem numa linha só. Ela é assunto do grupo
        // de lives, e o /ajuda é lido pela liga inteira — pra quem não
        // participa das lives, a linha só gera "o que é isso?". Quem precisa
        // recebe o /live fixado no grupo certo.

        // /aceitar e /recusar SAÍRAM desta lista, mas continuam funcionando:
        // o código vem escrito na própria mensagem da proposta, e é lá que a
        // pessoa lê a instrução. Aqui eles só ocupavam a linha mais comprida
        // do /ajuda pra quem não tem proposta nenhuma esperando.
        . "/lendas — os marcados como LENDA\n"
        . "/emtela — as vagas de tela da próxima live\n"
        . "/hall — o Hall da Fama\n"
        . "/premios — os prêmios da temporada\n"
        . "/estatisticas — recordes e curiosidades da liga
"
        . "/apostas — os eventos abertos pra palpitar, e o prazo de cada um\n"
        . "/guia — o guia do GM\n\n"
        /* O Clube leva UMA linha no /ajuda, e não as seis. A lista é lida
           pela liga inteira, e seis linhas de um assunto que não é basquete
           empurrariam o resto pra fora. O /clube é que é o menu dele. */
        . "*Clube FBA* _(séries, e o que mais vier)_\n"
        . "/clube — o que dá pra ver e marcar por aqui\n\n"
        // /quizaqui existe e continua funcionando, mas fica FORA desta lista:
        // é comando de organização, usado uma vez pra apontar onde o quiz sai.
        // Numa ajuda que a liga inteira lê, ele só gera "o que é isso?".
        . "Ex.: /comparar lebron x tatum  •  /meucap  •  /minhastrades";
}

/**
 * /apostas mora em backend/apostas.php (apostasTextoParcial).
 *
 * A versão que ficava aqui mostrava só a opção na frente, e o comentário
 * dela defendia isso: a lista inteira "viraria uma parede de trinta linhas
 * que ninguém lê". A liga pediu o contrário — quer a parcial completa, com
 * a porcentagem de cada opção e a mais votada em negrito — então a decisão
 * foi revista. O limite de eventos continua existindo pra parede não
 * acontecer de verdade.
 *
 * Foi pro backend porque a conta das porcentagens é a MESMA do site, e
 * tê-la escrita aqui era a terceira cópia dela.
 */

/**
 * O jogador que ninguém tem, enquanto ele ainda pode ser reivindicado.
 *
 * Quem é dispensado deixa de existir em `players` — vai pra waiver_retention
 * por 48h e depois pro free_agents. Até aqui o /jogador procurava só em
 * `players`, então o dispensado respondia "não achei", que no grupo lê como
 * "esse jogador não existe" e não como "esse jogador está livre". Quem
 * pergunta pelo nome de um dispensado quer exatamente a resposta que faltava:
 * ele está sem clube, e onde pegar.
 *
 * A tabela guarda a ficha à mão (nome, idade, OVR), sem skills nem lançamento
 * de temporada — o jogador que voltar pra um elenco nasce de novo em
 * `players`. Por isso a ficha de sem clube é curta: é o que existe.
 */
/**
 * A ÚNICA DISPENSA QUE A BUSCA MOSTRA.
 *
 * Sem clube era de todas as divisões e incluía a free agency inteira, e o
 * resultado era ruído: buscar "diop" no grupo devolvia o DeSagana Diop do
 * Orlando Magic E um segundo DeSagana Diop de 62 OVR parado na free agency da
 * ROOKIE. Dois jogadores com o mesmo nome, e só um deles é uma pergunta que
 * alguém fez.
 *
 * A dispensa da ELITE fica porque ela é a única com PRAZO: o jogador está no
 * waiver, dá pra reivindicar, e saber disso muda o que o GM faz hoje. Free
 * agency não tem prazo e as outras divisões não reivindicam — listar as duas
 * é encher a resposta com nomes que ninguém vai buscar.
 */
const WC_DISPENSA_DIVISAO = 'ELITE';

function wcSemClube(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): array
{
    $linhas = [];

    try {
        /* SÓ O WAIVER ABERTO DA ELITE. A divisão está na consulta e não num
           filtro depois porque o LIMIT 8 é do banco: filtrando aqui, oito
           dispensados da ROOKIE empurrariam o da ELITE pra fora do resultado
           antes de o PHP ver. */
        $st = $pdo->prepare("
            SELECT x.name, x.age, x.position, x.secondary_position, x.ovr AS ovr,
                   x.league, x.expires_at, x.player_id, x.team_id AS saiu_de_id,
                   CONCAT(COALESCE(t.city,''), ' ', COALESCE(t.name,'')) AS saiu_de
              FROM waiver_retention x
              LEFT JOIN teams t ON t.id = x.team_id
             WHERE x.status = 'open' AND x.expires_at > NOW()
               AND x.league = ? AND x.name LIKE ?
             ORDER BY x.ovr DESC
             LIMIT 8");
        $st->execute([WC_DISPENSA_DIVISAO, '%' . $termo . '%']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['onde'] = 'waiver';
            $linhas[]  = $r;
        }
    } catch (Throwable $e) {
        error_log('wcSemClube (waiver): ' . $e->getMessage());
    }

    return $linhas;
}

/**
 * O passado de quem está sem clube: as letras e a última temporada.
 *
 * Nem waiver nem free agency guardam skill — quem sai do elenco sai da tabela
 * `players` e leva as colunas com ele. Mas o `player_season_log` fica: é o
 * retrato que o snapshot de fim de temporada tira de cada jogador, com OVR,
 * idade e as dez letras. Então a ficha do dispensado é montada de lá, e por
 * isso ela diz de que temporada as letras são — são o último retrato, não o
 * estado de agora.
 *
 * O caminho até o log depende de onde ele está:
 *   waiver      → guarda player_id, é ligação direta.
 *   free agency → não guarda; casa por nome + liga + time de origem, que é o
 *                 bastante pra separar dois homônimos em divisões diferentes
 *                 (existe um Brook Lopez na ELITE e outro na NEXT).
 */
function wcSemClubeHistorico(PDO $pdo, array $p): array
{
    $vazio = ['skills' => [], 'letras' => [], 'stats' => null, 'temporada' => null];

    try {
        $pid = (int)($p['player_id'] ?? 0);
        $log = null;

        if ($pid > 0) {
            $st = $pdo->prepare("SELECT * FROM player_season_log WHERE player_id = ?
                                  ORDER BY season_number DESC, id DESC LIMIT 1");
            $st->execute([$pid]);
            $log = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        if (!$log) {
            $sql = "SELECT * FROM player_season_log
                     WHERE player_name = ? AND league = ?";
            $par = [$p['name'], $p['league']];
            if (!empty($p['saiu_de_id'])) { $sql .= " AND team_id = ?"; $par[] = (int)$p['saiu_de_id']; }
            $sql .= " ORDER BY season_number DESC, id DESC LIMIT 1";
            $st = $pdo->prepare($sql);
            $st->execute($par);
            $log = $st->fetch(PDO::FETCH_ASSOC) ?: null;

            // Sem o time de origem no log (foi trocado antes de ser dispensado):
            // o nome dentro da divisão já é desempate suficiente.
            if (!$log && !empty($p['saiu_de_id'])) {
                $st = $pdo->prepare("SELECT * FROM player_season_log
                                      WHERE player_name = ? AND league = ?
                                      ORDER BY season_number DESC, id DESC LIMIT 1");
                $st->execute([$p['name'], $p['league']]);
                $log = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            }
        }

        if (!$log) return $vazio;
        if ($pid <= 0) $pid = (int)($log['player_id'] ?? 0);

        /* `letras` são as colunas cruas do log: o sistema_proficiencia lê
           skill_* direto, do mesmo jeito que leria a linha de `players`. */
        $letras = [];
        foreach (array_keys(WC_SKILLS) as $col) {
            if (isset($log[$col]) && $log[$col] !== '') $letras[$col] = $log[$col];
        }

        return [
            'skills'    => wcSkillsDoJogador($log),
            'letras'    => $letras,
            'stats'     => $pid > 0 ? wcStatsDoJogador($pdo, $pid) : null,
            'temporada' => $log['season_number'] ?? null,
        ];
    } catch (Throwable $e) {
        error_log('wcSemClubeHistorico: ' . $e->getMessage());
        return $vazio;
    }
}

/** A ficha de quem está sem clube. `$comClube` são as ligas onde ele TEM time. */
function wcFichaSemClube(PDO $pdo, array $linhas, string $termo, array $comClube = []): string
{
    $nota = $comClube
        ? "\n\n_esse nome também tem time na " . implode(', ', $comClube) . "_"
        : '';

    if (count($linhas) > 1) {
        $l = array_map(function ($p) {
            return '• *' . $p['name'] . '* — ' . (int)$p['ovr'] . ' OVR, '
                . $p['position'] . ', ' . (int)$p['age'] . ' anos — Sem Clube ('
                . $p['league'] . ', no waiver)';
        }, $linhas);
        return "Achei " . count($linhas) . " sem clube com \"{$termo}\":\n"
             . implode("\n", $l) . $nota;
    }

    $p   = $linhas[0];
    $pos = $p['position'] . (!empty($p['secondary_position']) ? '/' . $p['secondary_position'] : '');
    $txt = "*{$p['name']}*\n"
         . "*Sem Clube* — {$p['league']}\n\n"
         . 'OVR: *' . (int)$p['ovr'] . "*\n"
         . "Posição: {$pos}\n"
         . 'Idade: ' . (int)$p['age'] . " anos\n";

    if (trim((string)($p['saiu_de'] ?? '')) !== '') {
        $txt .= 'Saiu do ' . trim((string)$p['saiu_de']) . "\n";
    }

    /* O RAMO DA FREE AGENCY SAIU JUNTO COM A CONSULTA DELA: aqui só chega
       quem está no waiver aberto da ELITE, e um 'else' que nunca roda é
       pior que não existir — ele promete um caso que a busca não tem. */
    $ate = null;
    try { $ate = new DateTime((string)$p['expires_at']); } catch (Throwable $e) { }
    $txt .= "\n⏳ *No waiver*" . ($ate ? ' até ' . $ate->format('d/m H:i') : '')
          . " — depois disso cai no free agency.\n";

    /* Números e letras do último retrato que existe dele. @see wcSemClubeHistorico */
    $h = wcSemClubeHistorico($pdo, $p);

    if ($h['stats']) {
        $s = $h['stats'];
        $txt .= "\n📊 *Última temporada*\n"
              . wcNum($s['pts_pg']) . ' pts · ' . wcNum($s['reb_pg']) . ' reb · ' . wcNum($s['ast_pg']) . " ast\n"
              . wcNum($s['stl_pg']) . ' STL · ' . wcNum($s['blk_pg']) . ' BLK · ' . wcNum($s['min_pg']) . ' min'
              . ($s['fg_pct'] !== null ? ' · ' . wcNum($s['fg_pct']) . '% fg' : '')
              . ' em ' . (int)$s['games'] . " jogos\n";
    }

    if ($h['skills']) {
        // A temporada entra no rótulo: são as letras do último snapshot dele, e
        // quem lê "Skills" numa ficha de dispensado merece saber de quando é.
        $txt .= "\n⭐ *Skills*" . ($h['temporada'] ? ' _(T' . (int)$h['temporada'] . ')_' : '') . "\n";
        $pares = array_chunk(array_map(
            fn($k, $v) => $k . ' *' . $v . '*',
            array_keys($h['skills']), $h['skills']
        ), 2);
        foreach ($pares as $par) $txt .= implode('  ·  ', $par) . "\n";

        try {
            require_once dirname(__DIR__) . '/backend/sistema_proficiencia.php';
            if ($melhor = sistemaMelhorDoJogador($p + $h['letras'])) {
                $txt .= "\n🎯 Melhor sistema: *{$melhor['nome']}* "
                      . sistemaEstrelasTexto($melhor['estrelas']) . "\n";
            }
        } catch (Throwable $e) {
            error_log('wcFichaSemClube (sistema): ' . $e->getMessage());
        }
    }

    return rtrim($txt) . $nota;
}

/**
 * /historico — a carreira do jogador na liga, temporada por temporada.
 *
 * O `/jogador` responde "como ele está hoje"; este responde "o que ele já
 * fez aqui". São perguntas diferentes e a segunda não tinha resposta: pra
 * saber se o veterano de 34 anos sempre foi assim ou caiu de produção, só
 * olhando tela por tela.
 *
 * ── DE ONDE VEM CADA PEDAÇO ──────────────────────────────────────────
 *
 * OVR, idade e time saem do `player_season_log`, o retrato que o fim de
 * temporada tira de cada jogador. As estatísticas saem do
 * `player_season_stats`, que é outra tabela e nem sempre está preenchida —
 * a linha existe mesmo sem elas, porque "jogou e ninguém lançou" é
 * informação, e esconder a temporada faria a carreira parecer menor.
 *
 * ── O HISTÓRICO É DO NOME, NÃO DO ID ─────────────────────────────────
 *
 * Dispensa apaga a linha em `players` e quem volta nasce com id novo: um
 * jogador com quatro passagens pela Free Agency tem o passado fatiado em
 * quatro ids. Por isso a busca é por NOME + LIGA, que é o que sobrevive —
 * a mesma chave que o religamento do histórico usa.
 * @see backend/historico_jogador.php
 */
/** Quantas temporadas o /historico mostra. O resto fica no resumo do pé. */
const WC_HISTORICO_TEMPORADAS = 3;

function wcHistorico(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): string
{
    if ($termo === '') return "Use assim: /historico lebron";

    /* ── A LIGA DO GRUPO É TRAVA, NÃO PREFERÊNCIA ────────────────────
       Pedido do Marcos (16/10/2026): "somente o jogador da liga que é o
       grupo". O /jogador desempata pela liga do grupo mas cai nas outras
       quando não acha — e aí, num grupo da NEXT, perguntar por um nome
       que só existe na ELITE devolvia a carreira de um jogador que não é
       aquele. Como 340 nomes existem em mais de uma liga, a resposta
       parecia certa e era de outra pessoa.

       Grupo sem liga registrada continua procurando em todas: lá não há
       o que travar, e devolver nada seria pior. @see wcLigaPreferida */
    $ligaTrava = strtoupper(trim((string)$ligaDoGrupo));
    $ligaTrava = in_array($ligaTrava, WC_DIVISOES, true) ? $ligaTrava : null;

    $ovr = wcColunaOvr($pdo);
    $ordem = wcOrdemLiga($ligaDoGrupo);
    $filtroLiga = $ligaTrava ? ' AND t.league = ?' : '';
    $par = ['%' . $termo . '%'];
    if ($ligaTrava) $par[] = $ligaTrava;
    $st = $pdo->prepare("SELECT p.id, p.name, p.age, p.{$ovr} AS ovr, t.league,
                                CONCAT(t.city,' ',t.name) AS time
                           FROM players p JOIN teams t ON t.id = p.team_id
                          WHERE p.name LIKE ?{$filtroLiga}
                       ORDER BY {$ordem}, p.{$ovr} DESC LIMIT 8");
    $st->execute($par);
    $achados = $st->fetchAll(PDO::FETCH_ASSOC);

    /* Sem clube também tem passado — e é justamente de quem foi dispensado
       que se quer saber o que ele fazia. */
    $livres = wcSemClube($pdo, $termo, $ligaDoGrupo);
    if ($ligaTrava) {
        $livres = array_values(array_filter($livres,
            fn($x) => strtoupper((string)($x['league'] ?? '')) === $ligaTrava));
    }

    if (!$achados && !$livres) {
        /* Pode ter saído da liga de vez: o log continua lá. */
        $sqlAnt = "SELECT DISTINCT player_name, league FROM player_season_log
                    WHERE player_name LIKE ?" . ($ligaTrava ? ' AND league = ?' : '') . ' LIMIT 4';
        $parAnt = ['%' . $termo . '%'];
        if ($ligaTrava) $parAnt[] = $ligaTrava;
        $st = $pdo->prepare($sqlAnt);
        $st->execute($parAnt);
        $antigos = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$antigos) {
            /* Dizer EM QUE LIGA não se achou: sem isso, quem pergunta num
               grupo da NEXT por um jogador da ELITE lê "não existe". */
            return "Não achei jogador com \"{$termo}\""
                 . ($ligaTrava ? " na {$ligaTrava}." : '.');
        }
        if (count($antigos) > 1) {
            return "Achei mais de um com \"{$termo}\":\n"
                 . implode("\n", array_map(fn($a) => '• ' . $a['player_name'] . ' (' . $a['league'] . ')', $antigos));
        }
        $nome = $antigos[0]['player_name'];
        $liga = $antigos[0]['league'];
    } else {
        $pref = wcLigaPreferida($ligaDoGrupo);
        $daLiga = fn(array $r, string $d) => array_values(array_filter($r, fn($x) => ($x['league'] ?? '') === $d));
        $escolha = null;
        /* Com trava, a lista a varrer é de uma liga só — as consultas já
           vieram filtradas, e isto aqui é o que impede a varredura de
           continuar pelas outras divisões. */
        $ondeProcurar = $ligaTrava
            ? [$ligaTrava]
            : array_merge([$pref], array_values(array_diff(WC_DIVISOES, [$pref])));
        foreach ($ondeProcurar as $div) {
            $c = $daLiga($achados, $div) ?: $daLiga($livres, $div);
            if ($c) { $escolha = $c; break; }
        }
        if (!$escolha) $escolha = $achados ?: $livres;

        if (count($escolha) > 1) {
            return "Achei " . count($escolha) . " com \"{$termo}\":\n"
                 . implode("\n", array_map(fn($x) => '• *' . $x['name'] . '* — ' . ($x['time'] ?? 'Sem Clube')
                                                   . ' (' . $x['league'] . ')', $escolha))
                 . "\n\nMande o nome mais completo.";
        }
        $nome = $escolha[0]['name'];
        $liga = $escolha[0]['league'];
    }

    /* AS TEMPORADAS, EM ORDEM DE CALENDÁRIO DE VERDADE.

       A ordem era por `season_number`, e ele RECOMEÇA A CADA SPRINT: a NEXT
       já rodou dois, e a carreira do Kevin Durant lá tem as temporadas 1 a 8
       da edição de agora misturadas com as 8 a 20 do anterior. Ordenando
       assim, as três "últimas" eram 2042, 2043 e 2044 — anos de uma era que
       acabou em julho — e a temporada de 12/10, que é a de verdade, ficava no
       meio da lista. `seasons.start_date` é a data real, e é ela que sabe o
       que veio depois do quê.

       A TEMPORADA EM ANDAMENTO FICA DE FORA. Pedido do Marcos
       (16/10/2026): "a atual não deve ser contada". Ela ainda não tem
       estatística lançada, então entrava só pra ocupar três linhas
       dizendo "sem estatística" — e empurrava pra fora uma temporada
       fechada, que é o que se quer ver. `seasons.status` separa as duas:
       a de agora é a única 'draft' da liga, o resto é 'completed'.

       Por nome + liga, que é o que sobrevive à dispensa, com
       as estatísticas penduradas pela temporada e pelo id daquele ano — o
       mesmo nome pode ter ids diferentes ao longo da carreira. */
    $st = $pdo->prepare("SELECT l.season_number, l.year, l.team_name, l.ovr, l.age, l.position,
                                ps.games, ps.min_pg, ps.pts_pg, ps.reb_pg, ps.ast_pg,
                                ps.stl_pg, ps.blk_pg, ps.fg_pct
                           FROM player_season_log l
                      LEFT JOIN player_season_stats ps
                             ON ps.season_id = l.season_id AND ps.player_id = l.player_id
                      LEFT JOIN seasons s ON s.id = l.season_id
                          WHERE l.player_name = ? AND l.league = ?
                            AND s.status = 'completed'
                       ORDER BY s.start_date ASC, l.season_number ASC, l.id ASC");
    $st->execute([$nome, $liga]);
    $linhas = $st->fetchAll(PDO::FETCH_ASSOC);

    if (!$linhas) {
        return "*{$nome}* ({$liga})\nAinda não tem temporada fechada na liga — o histórico "
             . "só ganha linha quando a temporada encerra.";
    }

    /* ── SÓ AS TRÊS ÚLTIMAS ──────────────────────────────────────────
       Pedido do Marcos (16/10/2026). Uma carreira de nove temporadas
       virava uma parede de texto no grupo: cada ano são três linhas, e o
       WhatsApp corta a mensagem com um "Ler mais" que ninguém abre. As
       três últimas são a pergunta que se faz de verdade — como ele está
       agora e se vinha assim.

       O RESUMO DO PÉ CONTINUA SENDO DA CARREIRA INTEIRA: é uma linha só
       e é justamente o que responde "ele sempre foi isso?". Recortar
       também o resumo esconderia o pico de quem está em queda. */
    $todas  = $linhas;
    $linhas = array_slice($linhas, -WC_HISTORICO_TEMPORADAS);

    $txt = "📜 *{$nome}* — {$liga}\n";
    $time = null;
    foreach ($linhas as $l) {
        /* O time só aparece quando MUDA: repetir "Celestials" em oito linhas
           seguidas gasta a largura da tela do celular e esconde o que
           interessa, que é o número. A troca, essa sim, é notícia. */
        $mostraTime = $l['team_name'] !== $time;
        $time = $l['team_name'];

        $txt .= "\n*" . (int)$l['year'] . "*"
              . ($mostraTime ? ' · ' . $l['team_name'] : '')
              . "\n" . (int)$l['ovr'] . ' OVR · ' . (int)$l['age'] . ' anos'
              . ($l['position'] ? ' · ' . $l['position'] : '') . "\n";

        if ($l['games'] !== null) {
            $txt .= wcNum($l['pts_pg']) . ' pts · ' . wcNum($l['reb_pg']) . ' reb · '
                  . wcNum($l['ast_pg']) . " ast\n"
                  . wcNum($l['stl_pg']) . ' STL · ' . wcNum($l['blk_pg']) . ' BLK · '
                  . wcNum($l['min_pg']) . ' min'
                  . ($l['fg_pct'] !== null ? ' · ' . wcNum($l['fg_pct']) . '% fg' : '')
                  . ' em ' . (int)$l['games'] . " jogos\n";
        } else {
            $txt .= "_sem estatística lançada_\n";
        }
    }

    /* ── A MÉDIA DA CARREIRA NO PÉ ───────────────────────────────────
       Pedido do Marcos (16/10/2026): "coloca as médias históricas dele no
       geral", no lugar da linha que contava temporadas e o melhor ano.
       Faz sentido: a lista já mostra os três últimos anos um a um, e o
       que ela não responde é o tamanho do jogador no geral.

       PESADA POR JOGOS, e não a média das médias. Uma temporada de 9
       jogos a 30 pontos não vale o mesmo que uma de 82 a 20 — somando
       as duas médias e dividindo por dois, o ano curto mentiria pra
       cima. Soma pts_pg × jogos e divide pelo total de jogos, que é a
       média de verdade da carreira. */
    $comStats = array_values(array_filter($todas, fn($l) => $l['games'] !== null && (int)$l['games'] > 0));
    $jogos = array_sum(array_map(fn($l) => (int)$l['games'], $comStats));

    $txt .= "\n*Carreira* · " . count($todas) . ' temporada' . (count($todas) === 1 ? '' : 's');

    if ($jogos > 0) {
        /* CADA ESTATÍSTICA TEM O SEU PRÓPRIO DIVISOR. A temporada pode ter
           jogos lançados e o campo vazio — o Durant tem 2 das 5 sem fg_pct —
           e dividir pelo total de jogos conta esses jogos como zero: o
           aproveitamento dele saiu 31,8% num cara que faz 50% todo ano. Só
           entram no divisor os jogos das temporadas que têm aquele número. */
        $media = function (string $campo) use ($comStats) {
            $soma = 0.0; $base = 0;
            foreach ($comStats as $l) {
                if ($l[$campo] === null) continue;
                $soma += (float)$l[$campo] * (int)$l['games'];
                $base += (int)$l['games'];
            }
            return $base > 0 ? $soma / $base : null;
        };
        $fg = $media('fg_pct');
        $txt .= " em {$jogos} jogos\n"
              . wcNum($media('pts_pg')) . ' pts · ' . wcNum($media('reb_pg')) . ' reb · '
              . wcNum($media('ast_pg')) . " ast\n"
              . wcNum($media('stl_pg')) . ' STL · ' . wcNum($media('blk_pg')) . ' BLK · '
              . wcNum($media('min_pg')) . ' min'
              . ($fg !== null ? ' · ' . wcNum($fg) . '% fg' : '');
    } else {
        /* Carreira sem nenhuma estatística lançada: dizer isso é melhor do
           que escrever uma linha de zeros que pareceria desempenho. */
        $txt .= ' · nenhuma estatística lançada ainda';
    }

    if (count($todas) > count($linhas)) {
        $txt .= "\n_acima, as " . count($linhas) . ' últimas temporadas_';
    }
    return $txt;
}
function wcJogador(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): string
{
    if ($termo === '') return "Use assim: /jogador lebron";

    $ovr = wcColunaOvr($pdo);
    $ordem = wcOrdemLiga($ligaDoGrupo);
    $st = $pdo->prepare("
        SELECT p.id, p.name, p.age, p.height, p.position, p.secondary_position, p.{$ovr} AS ovr,
               p.badges_count, p.badge_name,
               p.seasons_in_league, p.team_id, COALESCE(p.is_lenda, 0) AS is_lenda,
               p.drafted_season_number,
               " . wcColunasSkill('p') . ",
               t.city, t.mascot, t.name AS team_name, t.league
        FROM players p JOIN teams t ON t.id = p.team_id
        WHERE p.name LIKE ?
        ORDER BY {$ordem}, p.{$ovr} DESC
        LIMIT 8
    ");
    $st->execute(['%' . $termo . '%']);
    $achados = $st->fetchAll(PDO::FETCH_ASSOC);

    /* SEM CLUBE — @see wcSemClube. A liga do grupo decide quem responde: numa
       divisão onde o cara foi dispensado, "Sem Clube" é a resposta certa mesmo
       que ele tenha time em outra (a ROOKIE reaproveita jogador da ELITE, e
       sem isso o dispensado da ELITE respondia com o time dele na ROOKIE). */
    $semClube = wcSemClube($pdo, $termo, $ligaDoGrupo);
    $pref     = wcLigaPreferida($ligaDoGrupo);

    if (!$achados && !$semClube) return "Não achei jogador com \"{$termo}\".";

    /* O mesmo jogador existe na ELITE e na ROOKIE — sem desempate, toda busca
       no Chat Off Geral virava "Achei 2 com lebron". É a conta do wcSoDaLiga,
       feita aqui porque as DUAS fontes entram nela: o dispensado da NEXT que
       ainda tem time na ELITE precisa que a NEXT ganhe o desempate, senão a
       resposta no grupo da NEXT é o time errado — e foi o que aconteceu
       enquanto só quem tinha clube era consultado. */
    $todos      = $achados;
    $ordemLigas = array_merge([$pref], array_values(array_diff(WC_DIVISOES, [$pref])));
    $daLiga     = fn(array $rows, string $div) => array_values(array_filter($rows, fn($r) => ($r['league'] ?? '') === $div));

    $achados = $livres = [];
    foreach ($ordemLigas as $div) {
        if ($daLiga($todos, $div) || $daLiga($semClube, $div)) {
            $achados = $daLiga($todos, $div);
            $livres  = $daLiga($semClube, $div);
            break;
        }
    }
    // Nenhuma divisão conhecida: devolve como veio em vez de zerar a busca.
    if (!$achados && !$livres) { $achados = $todos; $livres = $semClube; }

    // Vários: lista enxuta, senão a mensagem vira parede de texto no grupo.
    if (count($achados) + count($livres) > 1) {
        $linhas = array_map(function ($p) {
            return '• *' . $p['name'] . '* — ' . $p['ovr'] . ' OVR, '
                . $p['position'] . ', ' . $p['age'] . ' anos — '
                . wcNomeDoTime($p) . ' (' . $p['league'] . ')';
        }, $achados);
        foreach ($livres as $p) {
            // Só vem waiver da ELITE por aqui — @see wcSemClube.
            $linhas[] = '• *' . $p['name'] . '* — ' . (int)$p['ovr'] . ' OVR, '
                . $p['position'] . ', ' . (int)$p['age'] . ' anos — *Sem Clube* ('
                . $p['league'] . ', no waiver)';
        }
        return "Achei " . count($linhas) . " com \"{$termo}\":\n" . implode("\n", $linhas);
    }

    // Só o sem clube casou: a ficha é a dele.
    if (!$achados) {
        return wcFichaSemClube($pdo, $livres, $termo,
            array_values(array_unique(array_column($todos, 'league'))));
    }

    return wcFichaDoJogador($pdo, $achados[0]);
}

/**
 * A FICHA COMPLETA DE UM JOGADOR, em texto de WhatsApp.
 *
 * Morava dentro do wcJogador, que é quem resolve o nome digitado. Saiu de
 * lá porque a tela de Jogadores quer a MESMA ficha no botão de copiar, e
 * reescrevê-la em JavaScript daria duas fichas que divergem na primeira
 * mudança — foi assim que o /cap e o dashboard já discordaram do CAP.
 *
 * Recebe o jogador JÁ RESOLVIDO: quem chama é que sabe como achou (busca
 * por nome no bot, id na tela).
 *
 */
function wcFichaDoJogador(PDO $pdo, array $p): string
{
    $pos = $p['position'] . ($p['secondary_position'] ? '/' . $p['secondary_position'] : '');
    $txt = "*{$p['name']}*" . (!empty($p['is_lenda']) ? ' 👑 LENDA' : '') . "\n"
        . wcNomeDoTime($p) . " — {$p['league']}\n\n"
        . "OVR: *{$p['ovr']}*\n"
        . "Posição: {$pos}\n"
        . (!empty($p['height']) ? "Altura: {$p['height']}\n" : '')
        /* Badges e altura só aparecem quando alguém preencheu: são campos que
           a liga enche à mão, jogador por jogador, e hoje 127 dos 1.821 têm
           altura. Linha vazia em ficha de jogador é ruído que ensina a pular a
           ficha inteira. O nome da badge entra junto quando existe — quem
           preencheu um sem o outro fica com o que preencheu. */
        . (!empty($p['badges_count'])
            ? 'Badges: *' . (int)$p['badges_count'] . '*'
              . (!empty($p['badge_name']) ? ' (' . $p['badge_name'] . ')' : '') . "\n"
            : (!empty($p['badge_name']) ? "Badge: {$p['badge_name']}\n" : ''))
        . "Idade: {$p['age']} anos\n"
        . "Temporadas na liga: " . (int)$p['seasons_in_league'] . "\n";

    // Salário só faz sentido onde a liga cobra folha em dinheiro.
    if (wcLigaEmSalario($pdo, (string)$p['league'])) {
        $cap = getTeamCapSummary($pdo, (int)$p['team_id']);
        foreach (($cap['roster'] ?? []) as $r) {
            if ((int)$r['id'] === (int)$p['id']) {
                $txt .= "Salário: *{$r['total_salary']}M*\n";
                break;
            }
        }
    }

    if ($s = wcStatsDoJogador($pdo, (int)$p['id'])) {
        // "ÚLTIMA temporada", e não "Temporada N": wcStatsDoJogador devolve o
        // lançamento mais recente que existe, que quase nunca é o da temporada
        // em andamento — ela só ganha estatística quando termina. Quem lia
        // "Temporada 2" no meio do ano 3 achava que era o desempenho de agora.
        // O número fica, porque diz DE QUANDO é o dado.
        $txt .= "\n📊 *Última temporada*\n"
              . wcNum($s['pts_pg']) . ' pts · ' . wcNum($s['reb_pg']) . ' reb · ' . wcNum($s['ast_pg']) . " ast\n"
              . wcNum($s['stl_pg']) . ' STL · ' . wcNum($s['blk_pg']) . ' BLK · ' . wcNum($s['min_pg']) . ' min'
              . ($s['fg_pct'] !== null ? ' · ' . wcNum($s['fg_pct']) . '% fg' : '')
              . ' em ' . (int)$s['games'] . " jogos\n";
    }

    if ($skills = wcSkillsDoJogador($p)) {
        $txt .= "\n⭐ *Skills*\n";
        // Duas por linha: dez linhas soltas viram parede de texto no celular.
        $pares = array_chunk(array_map(
            fn($k, $v) => $k . ' *' . $v . '*',
            array_keys($skills), $skills
        ), 2);
        foreach ($pares as $par) $txt .= implode('  ·  ', $par) . "\n";
    }

    /* EM QUE SISTEMA ELE RENDE MAIS — uma linha, no fim, e só o melhor.
       Os oito com estrela caberiam na tela do app, não numa mensagem de
       grupo: aqui a pergunta é "esse cara serve pro meu esquema?", e a
       resposta é o nome de um estilo. @see backend/sistema_proficiencia.php */
    require_once dirname(__DIR__) . '/backend/sistema_proficiencia.php';
    if ($melhor = sistemaMelhorDoJogador($p)) {
        $txt .= "\n🎯 Melhor sistema: *{$melhor['nome']}* "
              . sistemaEstrelasTexto($melhor['estrelas']) . "\n";
    } elseif (!empty($p['drafted_season_number'])) {
        /* O calouro é o único "sem ficha" que merece linha: ele acabou de ser
           escolhido e a pergunta vai aparecer no grupo de qualquer jeito.
           Para o resto vale a regra do arquivo — campo vazio não vira linha. */
        $txt .= "\n🎯 Melhor sistema: _ROOKIE, ficha técnica ainda não preenchida_\n";
    }

    return rtrim($txt);
}

/**
 * O quinteto titular, na ordem PG, SG, SF, PF, C.
 *
 * Não é "os 5 melhores": um time com três alas e nenhum pivô não joga com três
 * alas. Pra cada vaga eu procuro, nesta ordem — titular da posição, titular que
 * joga ali de segunda, qualquer um da posição, qualquer um que jogue ali de
 * segunda. Dentro de cada faixa vale o maior OVR, e ninguém ocupa duas vagas.
 *
 * Vaga sem candidato fica vazia em vez de ser preenchida com quem sobrou:
 * mostrar um armador de pivô esconderia justamente o buraco do elenco.
 *
 * Devolve [posição => jogador|null].
 */
/** ", lineup_slot" pro SELECT do elenco quando a coluna existe (lugar do titular na quadra). */
function wcColLugar(PDO $pdo): string
{
    return ensurePlayerLineupSlotColumn($pdo) ? ', lineup_slot' : '';
}

/**
 * As posições do jogador pro /time: "PG/SG" quando ele joga nas duas.
 *
 * O elenco já guarda a secundária (players.secondary_position) e ela decide
 * coisa de verdade — é por ela que um SF fecha o PF no quinteto. Na mensagem
 * do grupo, porém, só a principal aparecia, e quem lia não tinha como saber
 * que o reserva cobre dois lugares.
 *
 * Secundária igual à principal, ou vazia, não vira barra: "PG/PG" não diz
 * nada. Sem posição nenhuma continua "--", que é o que a lista já usava.
 *
 * No QUINTETO a linha é sobre a vaga, não sobre o jogador: quem fecha o PF
 * aparece como PF mesmo sendo SF de origem. Por isso $vaga vem primeiro
 * quando é passada — a outra posição dele entra depois da barra, e assim a
 * linha diz as duas coisas: onde ele está jogando e onde mais ele joga.
 */
/** De armador a pivô — a ordem em que o banco é listado. */
const WC_ORDEM_POSICOES = ['PG' => 0, 'SG' => 1, 'SF' => 2, 'PF' => 3, 'C' => 4];

function wcPosicoesDoJogador(array $p, string $vaga = ''): string
{
    $principal = strtoupper(trim((string)($p['position'] ?? '')));
    $segunda   = strtoupper(trim((string)($p['secondary_position'] ?? '')));
    $vaga      = strtoupper(trim($vaga));

    if ($vaga !== '') {
        // A outra posição do jogador é a que não é a vaga que ele ocupa.
        $outra = '';
        foreach ([$principal, $segunda] as $x) {
            if ($x !== '' && $x !== $vaga) { $outra = $x; break; }
        }
        return $outra !== '' ? $vaga . '/' . $outra : $vaga;
    }

    if ($principal === '') return $segunda !== '' ? $segunda : '--';
    if ($segunda === '' || $segunda === $principal) return $principal;
    return $principal . '/' . $segunda;
}

function wcQuintetoTitular(array $elenco): array
{
    $vagas = ['PG' => null, 'SG' => null, 'SF' => null, 'PF' => null, 'C' => null];
    $usados = [];

    $pos = fn($p, $campo) => strtoupper(trim((string)($p[$campo] ?? '')));
    $ehTitular = fn($p) => ($p['role'] ?? '') === 'Titular';

    // Da preferência mais forte pra mais fraca. Só desce de faixa depois de
    // esgotar a anterior em TODAS as vagas seria pior: uma vaga sem titular
    // roubaria o titular de outra. Resolvo vaga a vaga, faixa a faixa.
    foreach (array_keys($vagas) as $vaga) {
        foreach ([
            // titular no lugar em que o GM escalou na quadra (principal ou secundária)
            fn($p) => $ehTitular($p) && taticaLugarEmQuadra($p) === $vaga,
            fn($p) => $ehTitular($p) && $pos($p, 'secondary_position') === $vaga,
            fn($p) => $pos($p, 'position') === $vaga,
            fn($p) => $pos($p, 'secondary_position') === $vaga,
        ] as $criterio) {
            $candidatos = array_filter($elenco, fn($p) => !in_array($p['name'], $usados, true) && $criterio($p));
            if (!$candidatos) continue;
            // O elenco já vem por OVR desc, então o primeiro é o melhor.
            $escolhido = reset($candidatos);
            $vagas[$vaga] = $escolhido;
            $usados[] = $escolhido['name'];
            break;
        }
    }

    // Passe de ajuste: a busca acima é gulosa, então pode deixar uma vaga vazia
    // com jogador sobrando no elenco. É o caso do time com dois SF, um deles
    // capaz de jogar PF: o melhor pega SF, o PF fica vazio e o outro SF não
    // entra. Aqui eu tento a troca — quem está numa vaga que ele cobre de
    // segunda desce pra vaga vazia, e o que sobrou assume a dele.
    foreach ($vagas as $vaga => $ocupante) {
        if ($ocupante !== null) continue;

        foreach ($vagas as $outraVaga => $outro) {
            if ($outro === null || $pos($outro, 'secondary_position') !== $vaga) continue;

            $substituto = null;
            foreach ($elenco as $p) {
                if (in_array($p['name'], $usados, true)) continue;
                if ($pos($p, 'position') === $outraVaga || $pos($p, 'secondary_position') === $outraVaga) {
                    $substituto = $p;
                    break;   // elenco já vem por OVR desc
                }
            }
            if (!$substituto) continue;

            $vagas[$vaga] = $outro;
            $vagas[$outraVaga] = $substituto;
            $usados[] = $substituto['name'];
            break;
        }
    }

    return $vagas;
}

function wcTime(PDO $pdo, string $termo, ?array $jaResolvido = null, ?string $ligaDoGrupo = null): string
{
    if ($jaResolvido) {
        $t = $jaResolvido;
    } else {
        if ($termo === '') return "Use assim: /time lakers";
        [$t, $erro] = wcResolverTime($pdo, $termo, $ligaDoGrupo);
        if ($erro) return $erro;
    }

    $ovr = wcColunaOvr($pdo);
    $lug = wcColLugar($pdo);
    $st = $pdo->prepare("SELECT id, name, position, secondary_position{$lug}, role, age, {$ovr} AS ovr
                         FROM players WHERE team_id = ? ORDER BY {$ovr} DESC");
    $st->execute([(int)$t['id']]);
    $elenco = $st->fetchAll(PDO::FETCH_ASSOC);

    // Salário por jogador (só ELITE). Fora dela o mapa vem vazio e as linhas
    // saem como sempre saíram, sem 0M pendurado.
    $salarios = capSalariosDoTime($pdo, (int)$t['id'], (string)$t['league']);
    $sal = fn($p) => isset($salarios[(int)($p['id'] ?? 0)]) ? ' | ' . $salarios[(int)$p['id']] . 'M' : '';

    $txt = '*' . wcNomeDoTime($t) . "*\n"
        . $t['league'] . ($t['conference'] ? ' — ' . $t['conference'] : '') . "\n"
        . 'GM: ' . ($t['gm'] ?: 'sem dono') . "\n\n"
        . 'Elenco: ' . count($elenco) . " jogadores\n";

    if (wcLigaEmSalario($pdo, (string)$t['league'])) {
        $cap = getTeamCapSummary($pdo, (int)$t['id']);
        $espaco = (int)$cap['space'];
        $txt .= "Folha: *{$cap['payroll']}M* de {$cap['cap_max']}M"
             . ' (' . ($espaco >= 0 ? "sobra {$espaco}M" : 'estourou ' . abs($espaco) . 'M') . ")\n";
    } else {
        // RISE, NEXT e ROOKIE não têm folha em dinheiro — o CAP delas é a soma
        // de OVR, e era a única linha do /time que só a ELITE via.
        $txt .= wcLinhaCapOvr(wcCapPorOvr($pdo, $t));
    }

    // A posição na temporada corrente. Não sai campanha de vitórias e derrotas
    // porque ela não é cadastrada em lugar nenhum: o que o admin lança é a
    // ORDEM final, e "0-0" ao lado de todo time só dava a impressão errada de
    // que a temporada não tinha começado.
    $temp = wcTemporadaAtiva($pdo, (string)$t['league']);
    if ($temp) {
        $st = $pdo->prepare("SELECT position FROM season_standings
                             WHERE season_id = ? AND team_id = ?");
        $st->execute([(int)$temp['id'], (int)$t['id']]);
        $pos = $st->fetchColumn();
        if ($pos) $txt .= "Classificação: {$pos}º\n";
    }

    if ($elenco) {
        $quinteto = wcQuintetoTitular($elenco);

        $txt .= "\n*Quinteto titular:*\n";
        foreach ($quinteto as $vaga => $p) {
            $txt .= $p
                ? wcPosicoesDoJogador($p, $vaga) . ": {$p['name']} {$p['ovr']} | {$p['age']}y" . $sal($p) . "\n"
                : "{$vaga}: _sem jogador na posição_\n";
        }

        // O banco é quem o GM marcou como banco, e só. Era "todo mundo que
        // não coube no quinteto", o que misturava reserva de verdade com
        // titular que perdeu a vaga pra um companheiro de mesma posição —
        // duas coisas diferentes na mesma lista.
        //
        // DE ARMADOR A PIVÔ, não por OVR: quem lê procura "quem cobre o garrafão",
        // e uma lista por OVR espalha os pivôs no meio. A posição PRINCIPAL manda
        // (a secundária ainda sai no rótulo, "PF/C"); OVR só desempata dentro dela.
        //
        // Quem está marcado como Banco mas subiu ao quinteto (acontece quando
        // a posição não tem titular) sai daqui: o quinteto já mostrou ele, e
        // repetir o mesmo nome duas vezes na mensagem parece defeito.
        $noQuinteto = [];
        foreach ($quinteto as $p) {
            if ($p) $noQuinteto[] = $p['name'];
        }
        $banco = array_values(array_filter($elenco,
            fn($p) => strcasecmp(trim((string)($p['role'] ?? '')), 'Banco') === 0
                   && !in_array($p['name'], $noQuinteto, true)));

        usort($banco, function (array $a, array $b): int {
            $ord = fn(array $p): int => WC_ORDEM_POSICOES[strtoupper(trim((string)($p['position'] ?? '')))] ?? 99;
            return ($ord($a) <=> $ord($b)) ?: ((int)($b['ovr'] ?? 0) <=> (int)($a['ovr'] ?? 0));
        });

        if ($banco) {
            $txt .= "\n*Banco:* (" . count($banco) . ")\n";
            foreach ($banco as $p) {
                // "PG/SG" quando ele joga nas duas. @see wcPosicoesDoJogador
                $txt .= wcPosicoesDoJogador($p) . ": {$p['name']} {$p['ovr']} | {$p['age']}y" . $sal($p) . "\n";
            }
        }
    }
    return rtrim($txt);
}

function wcCap(PDO $pdo, string $termo, ?array $jaResolvido = null, ?string $ligaDoGrupo = null): string
{
    if ($jaResolvido) {
        $t = $jaResolvido;
    } else {
        if ($termo === '') return "Use assim: /cap lakers";
        [$t, $erro] = wcResolverTime($pdo, $termo, $ligaDoGrupo);
        if ($erro) return $erro;
    }

    // NEXT/RISE/ROOKIE não têm folha em dinheiro — o CAP delas é a soma dos
    // CAP_TOP_N maiores OVR do elenco contra a faixa min/max da liga (mesma
    // conta de wcCapPorOvr/topOvrCap, a que o dashboard e o /time usam).
    if (!wcLigaEmSalario($pdo, (string)$t['league'])) {
        $c = wcCapPorOvr($pdo, $t);

        $stJog = $pdo->prepare('SELECT name, position, ovr FROM players WHERE team_id = ? ORDER BY ovr DESC LIMIT ' . CAP_TOP_N);
        $stJog->execute([(int)$t['id']]);
        $jogadores = $stJog->fetchAll(PDO::FETCH_ASSOC);

        $txt = '*Cap — ' . wcNomeDoTime($t) . "*\n" . wcLinhaCapOvr($c);
        if ($jogadores) {
            $txt .= "\n*Quem conta (top " . CAP_TOP_N . " OVR):*\n";
            foreach ($jogadores as $j) {
                $txt .= "• {$j['name']} ({$j['position']}) — {$j['ovr']}\n";
            }
        }
        return rtrim($txt);
    }

    $cap = getTeamCapSummary($pdo, (int)$t['id']);
    $espaco = (int)$cap['space'];
    $rotulo = [
        'over_the_cap'  => '🔴 acima do teto',
        'abaixo_do_piso' => '🟡 abaixo do piso',
        'dentro_do_cap' => '🟢 dentro do cap',
    ][$cap['status']] ?? $cap['status'];

    $txt = '*Cap — ' . wcNomeDoTime($t) . "*\n{$rotulo}\n\n"
        . "Folha: *{$cap['payroll']}M*\n"
        . "Teto: {$cap['cap_max']}M (base {$cap['cap_base']}M)\n"
        . "Piso: {$cap['cap_floor']}M\n"
        . ($espaco >= 0 ? "Espaço: *{$espaco}M*\n" : "Estouro: *" . abs($espaco) . "M*\n");

    if ((int)$cap['cap_flex_total'] > 0) {
        $txt .= "Cap Flex: +{$cap['cap_flex_total']}M ({$cap['cap_flex_used_slots']} de {$cap['cap_flex_max_players']})\n";
    }

    $roster = $cap['roster'] ?? [];
    usort($roster, fn($a, $b) => (int)$b['total_salary'] <=> (int)$a['total_salary']);
    if ($roster) {
        $txt .= "\n*Maiores salários:*\n";
        foreach (array_slice($roster, 0, 6) as $r) {
            /* DE QUEM VEM O CAP FLEX, ao lado do nome. A linha "Cap Flex: +13M (2 de 2)" lá em
               cima dá o total e não diz de quem é — e foi exatamente isso que fez um GM achar
               que o 87 dele não estava gerando nada. "+3M" é o que está somando no teto;
               "(3M)" é quem tem direito mas ficou fora do limite de dois por time. Mesma
               notação da tela de Folha & Cap, pra não ensinar dois idiomas ao mesmo GM. */
            $flex = '';
            if (!empty($r['cap_flex_counted']))        $flex = " +{$r['cap_flex_value']}M";
            elseif (!empty($r['cap_flex_eligible']))   $flex = " ({$r['cap_flex_value']}M)";
            $txt .= "• {$r['name']} — {$r['total_salary']}M{$flex}\n";
        }
    }
    return rtrim($txt);
}

function wcPicks(PDO $pdo, string $termo, ?array $jaResolvido = null, ?string $ligaDoGrupo = null): string
{
    if ($jaResolvido) {
        $t = $jaResolvido;
    } else {
        if ($termo === '') return "Use assim: /picks lakers";
        [$t, $erro] = wcResolverTime($pdo, $termo, $ligaDoGrupo);
        if ($erro) return $erro;
    }

    // swap_type e protection entram porque uma pick com condição não vale o
    // mesmo que uma limpa — e é justamente numa troca que /picks é usado.
    ensurePickProtectionSchema($pdo);
    $st = $pdo->prepare("
        SELECT p.season_year, p.round, p.original_team_id, p.swap_type,
               p.protection, p.protection_resultado,
               o.city AS o_city, o.name AS o_name
        FROM picks p
        LEFT JOIN teams o ON o.id = p.original_team_id
        WHERE p.team_id = ?
        ORDER BY p.season_year ASC, p.round ASC
    ");
    $st->execute([(int)$t['id']]);
    $picks = $st->fetchAll(PDO::FETCH_ASSOC);

    if (!$picks) return wcNomeDoTime($t) . ' não tem nenhuma pick.';

    /* PICK DE DRAFT QUE JÁ PASSOU NÃO É ATIVO.
       A lista vinha com todos os anos, do primeiro ao último, e as picks que
       ainda dá pra negociar ficavam no fim, depois de anos de história que não
       servem pra nada — e quem pede /picks está quase sempre montando troca.
       Quando o draft do ano corrente já aconteceu, nem ele entra: aquela
       classe foi sorteada e a pick virou jogador.
       Corte 0 significa que o sistema não sabe onde a liga está (sem sessão de
       draft na edição ativa); aí mostra tudo, que é melhor que esconder. */
    $corte = anoDeCorteDasPicks($pdo, (string)($t['league'] ?? ''));

    /* A CLASSE QUE ESTÁ NA MESA TAMBÉM SAI (pedido do Marcos, 04/12/2026).
       O corte compartilhado deixa a classe em disputa na lista DE PROPÓSITO:
       na Trade Machine ela é negociável enquanto o draft roda, e é isso que
       aquele corte descreve. Aqui a pergunta é outra — "o que o time tem" —,
       e a escolha que está sendo feita agora não é mais um ativo: pick usada
       não é apagada da tabela, então metade da classe já virou jogador e a
       lista mostrava as duas metades igual, com o GM perguntando por pick que
       não existe mais. É a mesma régua do modal de picks do teams.php. */
    $anoEmDraft = 0;
    try {
        $aberto = draftAbertoDaLiga($pdo, (string)($t['league'] ?? ''));
        $anoEmDraft = $aberto ? (int)$aberto['ano'] : 0;
        if ($anoEmDraft > 0 && $anoEmDraft + 1 > $corte) $corte = $anoEmDraft + 1;
    } catch (Throwable $e) {
        error_log('[whatsapp-cmd] classe em draft: ' . $e->getMessage());
    }

    if ($corte > 0) {
        $picks = array_values(array_filter($picks, fn($p) => (int)$p['season_year'] >= $corte));
        if (!$picks) {
            return wcNomeDoTime($t) . ($anoEmDraft > 0
                ? ' não tem pick nenhuma além da classe de ' . $anoEmDraft . ', que está no draft agora.'
                : ' não tem picks futuras — as que ele tinha já foram usadas no draft.');
        }
    }

    // Peso da pick no casamento salarial (só ELITE): quem lê /picks está quase
    // sempre montando troca, e sem o valor a pick não dá pra somar com nada.
    $comSalario = strtoupper(trim((string)$t['league'])) === 'ELITE'
               && wcLigaEmSalario($pdo, (string)$t['league']);

    /* LISTA POR RODADA, UMA PICK POR LINHA (pedido da liga, 12/09/2026).
       Antes era "2030: 1ª (5M) (do Phantoms), 1ª (5M)..." numa linha só por
       ano, difícil de ler no celular. Agora:
         *Picks 1º round:*
         -2028 — 5M
         -2028 (Slimmers) — 5M
       A própria vem antes das de outros times no mesmo ano. O valor só na
       ELITE, que é onde pick pesa no casamento salarial. */
    $porRodada = [];
    foreach ($picks as $p) {
        $proprio = (int)$p['original_team_id'] === (int)$t['id'];
        $linha = '-' . $p['season_year'] . ($proprio ? '' : ' (' . ($p['o_name'] ?: '?') . ')');
        // Condição da pick: protegida ou em swap.
        $swap = strtoupper(trim((string)($p['swap_type'] ?? '')));
        if ($swap === 'SB' || $swap === 'SW') $linha .= ' [swap ' . $swap . ']';
        if (protecaoValida($p['protection'] ?? null)) {
            $res = $p['protection_resultado'] ?? null;
            $linha .= $res === 'passou' ? ' [passou, era ' . protecaoRotulo($p['protection']) . ']'
                    : ($res === 'rolou' ? ' [não passou, ' . protecaoRotulo($p['protection']) . ']'
                    : ' [protegida ' . protecaoRotulo($p['protection']) . ']');
        }
        if ($comSalario) $linha .= ' — ' . capValorDaPickNaTroca((int)$p['round']) . 'M';
        $porRodada[(int)$p['round']][] = ['ano' => (int)$p['season_year'], 'proprio' => $proprio ? 0 : 1,
                                          'origem' => (string)$p['o_name'], 'linha' => $linha];
    }
    ksort($porRodada);

    $txt = '*Picks — ' . wcNomeDoTime($t) . "*\n";
    foreach ($porRodada as $rodada => $lista) {
        usort($lista, fn($a, $b) => [$a['ano'], $a['proprio'], $a['origem']] <=> [$b['ano'], $b['proprio'], $b['origem']]);
        $txt .= "\n*Picks {$rodada}º round:*\n" . implode("\n", array_column($lista, 'linha')) . "\n";
    }
    return rtrim($txt);
}

/**
 * O RANKING da liga — a pontuação acumulada, com títulos.
 *
 * É outra pergunta que a classificação, e as duas moravam no mesmo comando:
 * /ranking e /tabela caíam na mesma função e respondiam a tabela da
 * temporada. Só que ranking é a corrida do ciclo (seeds + playoffs + prêmios
 * somados), e classificação é a ordem de UMA temporada. Quem pede o ranking
 * no dia seguinte à virada não quer ouvir que a temporada nova ainda não tem
 * classificação.
 *
 * A FONTE É A MESMA DA TELA, e isso muda por liga. Onde a liga joga por bloco
 * (ELITE e ROOKIE), a classificação é a soma das temporadas com o corte de GM
 * — e é de lá que o número sai. Nas outras continua sendo teams.ranking_points,
 * que é o que a página mostra nelas.
 *
 * Antes era sempre teams.ranking_points, e na ROOKIE isso dava OUTRA tabela:
 * o grupo lia um ranking no bot e via outro no site, com times em ordem
 * diferente. Um ranking que diverge de si mesmo não serve pra nada.
 */
/**
 * /rankingsprint — a SPRINT ATUAL da liga, com a tabela dela.
 *
 * É outra pergunta que o /ranking. O /ranking é a corrida acumulada do ciclo;
 * este é o bloco em que a liga está agora — na ROOKIE, uma das 5 Sprints de 3
 * temporadas que valem R$ 40 e a subida pra Rise (comunicado dos admins em
 * 23/09/2026). É a pergunta que o GM faz no grupo: "como está a sprint?".
 *
 * A fonte é a MESMA da página de Rankings (backend/ranking_ciclos.php). Se o
 * bot tivesse a sua própria conta, o grupo e a tela mostrariam sprints
 * diferentes — e a que vale R$ 40 é uma só.
 */
function wcRankingSprint(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): string
{
    $liga = wcNormalizarLiga($termo !== '' ? $termo : ($ligaDoGrupo ?: 'ROOKIE'));
    if (!$liga) return "Liga não reconhecida. Use ELITE, NEXT, RISE ou ROOKIE.";

    require_once __DIR__ . '/../backend/ranking_ciclos.php';

    // NEXT e RISE não jogam em bloco: dizer isso é melhor que devolver a
    // tabela de outra liga ou uma lista vazia sem explicação.
    if (!in_array($liga, cicloLigas(), true)) {
        return "A {$liga} não é jogada em sprints.\n"
             . "Use */ranking {$liga}* pra pontuação do ciclo, ou *_/rankingsprint ROOKIE_*.";
    }

    try {
        $p = cicloPacoteDaLiga($pdo, $liga);
    } catch (Throwable $e) {
        error_log('[wcRankingSprint] ' . $e->getMessage());
        return "Não deu pra ler as sprints da {$liga} agora.";
    }

    $atual = null;
    foreach ($p['ciclos'] as $c) if ($c['ciclo'] === $p['ciclo_atual']) $atual = $c;
    if (!$atual) return "A {$liga} não tem sprint em andamento.";

    $rot = $p['rotulo'];
    // O rótulo muda de gênero entre as ligas ("a Sprint", "o Ciclo") e as
    // frases abaixo têm o rótulo dentro. Sem isso uma das duas sai errada.
    $f    = ($p['genero'] ?? 'm') === 'f';
    $esta = $f ? 'desta'  : 'deste';
    $nesta = $f ? 'nesta' : 'neste';
    $faixa = $atual['de'] === $atual['ate'] ? "T{$atual['de']}" : "T{$atual['de']}–{$atual['ate']}";

    $txt = "⚡ *{$rot} {$atual['ciclo']} · {$liga}*\n";
    $txt .= "_{$faixa} · estamos na T{$p['temporada_atual']}_";
    if ($p['premio']) $txt .= "\n_R$ {$p['premio']} pra quem ganhar_";
    $txt .= "\n\n";

    $tabela = $p['tabelas'][$atual['ciclo']] ?? [];
    // Só quem pontuou: numa sprint recém-começada, metade da liga está com
    // zero, e listar 30 times iguais não responde nada.
    $comPontos = array_values(array_filter($tabela, fn($l) => (int)$l['pontos'] > 0));

    if (!$comPontos) {
        $txt .= "Ninguém pontuou {$nesta} {$rot} ainda.\n";
        // Fecha com \n igual ao outro ramo: o bloco seguinte abre com um \n
        // pra separar, e sem este a fila colava na frase.
        $txt .= "_A pontuação entra quando a temporada é registrada._\n";
    } else {
        $pos = 0; $anterior = null; $mostrado = 0;
        foreach (array_slice($comPontos, 0, 12) as $l) {
            $mostrado++;
            // Empate divide a mesma posição, igual ao /ranking.
            if ((int)$l['pontos'] !== $anterior) { $pos = $mostrado; $anterior = (int)$l['pontos']; }
            $medalha = [1 => '🥇', 2 => '🥈', 3 => '🥉'][$pos] ?? ($pos . '.');
            // A alcunha, não o nome completo: no grupo a lista precisa caber
            // em uma linha, e dentro de uma liga a alcunha já identifica o
            // time. Ela vem pronta do banco — ver 'alcunha' em
            // backend/ranking_ciclos.php.
            $nome = (string)($l['alcunha'] ?: $l['time']);
            $txt .= "{$medalha} *{$nome}* — {$l['pontos']} pts";
            if ((int)($l['titulos'] ?? 0) > 0) $txt .= ' · ' . $l['titulos'] . '🏆';
            $txt .= "\n";
        }
        if (count($comPontos) > 12) {
            $txt .= "_… e mais " . (count($comPontos) - 12) . " com pontuação._\n";
        }
    }

    // Os blocos já decididos: no grupo, é a pergunta que vem logo depois.
    $fechadas = array_values(array_filter($p['ciclos'], fn($c) => $c['fechado'] && $c['tem_dados']));
    if ($fechadas) {
        $txt .= "\n*Já " . ($f ? 'decididas' : 'decididos') . "*\n";
        foreach ($fechadas as $c) {
            $campeao = (string)($c['campeao_curto'] ?: $c['campeao']);
            $txt .= "{$rot} {$c['ciclo']} — *{$campeao}* ({$c['pontos']} pts)\n";
        }
    }

    /* A FILA DE SUBIDA — a regra fechada pelos admins em 23/09/2026.
       É a pergunta que vem junto com "quem ganhou a Sprint", porque é pra
       isso que a Sprint serve: alimentar a lista de desistência. A conta sai
       de cicloFilaDeSubida (backend/ranking_ciclos.php), a mesma da tela.
       Liga sem subida (a ELITE) não recebe nada disto. */
    $sub = $p['subida'] ?? null;
    if ($sub && $sub['sobe_geral']) {
        $txt .= "\n🎟️ *Fila de desistência*\n";
        if ($sub['fila']) {
            foreach ($sub['fila'] as $i => $f) {
                $txt .= ($i + 1) . "º *{$f['nome']}* — {$rot} {$f['ciclo']}";
                // Vaga que desceu: sem dizer isso, a linha parece erro de quem
                // sabe quem ganhou o bloco.
                if ($f['repetido']) $txt .= " _(campeão repetido)_";
                $txt .= "\n";
            }
        } else {
            $txt .= "_Vazia — ninguém esperando vaga._\n";
        }
        $txt .= "_Desistiu na Rise, sobe o primeiro da fila. O campeão leva os "
              . "R$ {$p['premio']} de qualquer jeito._\n";

        if ($sub['geral']) {
            // Parcial, e a mensagem diz isso: a edição não acabou, e anunciar
            // "sobe" com a sprint correndo seria prometer vaga.
            $nomes = array_map(fn($g) => $g['nome'], $sub['geral']);
            $txt .= "\n_Pela geral sobem os {$sub['sobe_geral']} primeiros — hoje: "
                  . implode(', ', $nomes) . "._\n";
        }
        if ($sub['ja_subiram']) {
            $ja = array_map(fn($f) => "{$rot} {$f['ciclo']} ({$f['nome']})", $sub['ja_subiram']);
            $txt .= "_Já usadas: " . implode(', ', $ja) . "._\n";
        }
    }

    $futuras = count(array_filter($p['ciclos'], fn($c) => $c['futuro']));
    if ($futuras > 0) {
        $txt .= "\n_Faltam {$futuras} " . ($futuras === 1 ? $rot : $rot . 's') . " depois {$esta}._";
    }

    return rtrim($txt);
}

function wcRankingPontos(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): string
{
    $liga = wcNormalizarLiga($termo !== '' ? $termo : ($ligaDoGrupo ?: 'ELITE'));
    if (!$liga) return "Liga não reconhecida. Use ELITE, NEXT, RISE ou ROOKIE.";

    /* Liga de bloco: a conta é a da tela, não a coluna acumulada. */
    try {
        require_once __DIR__ . '/../backend/ranking_ciclos.php';
        if (in_array($liga, cicloLigas(), true)) {
            $linhas = array_map(fn($l) => [
                'city'    => '',
                'name'    => $l['alcunha'] ?? $l['time'],
                'mascot'  => '',
                'pontos'  => (int)$l['pontos'],
                'titulos' => (int)$l['titulos'],
            ], cicloClassificacaoGeral($pdo, $liga));
            return wcRankingTexto($liga, $linhas);
        }
    } catch (Throwable $e) {
        error_log('[wcRankingPontos] bloco: ' . $e->getMessage());
        // Cai no caminho antigo: ranking velho é melhor que erro no grupo.
    }

    try {
        $temTitulos = (bool)$pdo->query("SHOW COLUMNS FROM teams LIKE 'ranking_titles'")->fetch();
        $colTitulos = $temTitulos ? 'COALESCE(t.ranking_titles,0)' : '0';
        $st = $pdo->prepare("SELECT t.city, t.name, t.mascot,
                                    COALESCE(t.ranking_points,0) AS pontos,
                                    {$colTitulos} AS titulos
                               FROM teams t
                              WHERE t.league = ?
                           ORDER BY pontos DESC, titulos DESC, t.city, t.name");
        $st->execute([$liga]);
        $linhas = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('[wcRankingPontos] ' . $e->getMessage());
        return "Não deu pra ler o ranking da {$liga} agora.";
    }

    return wcRankingTexto($liga, $linhas);
}

/** O desenho da lista — os dois caminhos do /ranking escrevem igual. */
function wcRankingTexto(string $liga, array $linhas): string
{
    if (!$linhas) return "A {$liga} não tem times cadastrados.";
    // Ninguém pontuou ainda: dizer "1º com 0" pra liga inteira seria um
    // ranking que não ranqueia nada.
    if (!array_filter($linhas, fn($l) => (int)$l['pontos'] > 0)) {
        return "*Ranking {$liga}*\n\nNinguém pontuou ainda neste ciclo."
             . "\nA pontuação entra quando a temporada é registrada.";
    }

    // Só a alcunha, sem a cidade: dentro de uma liga ela já identifica o time
    // sozinha, e a lista inteira cabe na largura do celular sem quebrar linha.
    $curto = function (array $l): string {
        $n = trim((string)($l['name'] ?? ''));
        if ($n === '') $n = trim((string)($l['mascot'] ?? ''));
        return $n !== '' ? $n : wcNomeDoTime($l);
    };

    $txt = "🏆 *Ranking {$liga}*\n\n";
    $pos = 0; $anterior = null; $mostrado = 0;
    foreach ($linhas as $l) {
        $mostrado++;
        // Empate divide a mesma posição: dois times com 14 são os dois 3º.
        if ((int)$l['pontos'] !== $anterior) { $pos = $mostrado; $anterior = (int)$l['pontos']; }
        $medalha = [1 => '🥇', 2 => '🥈', 3 => '🥉'][$pos] ?? ($pos . '.');
        $txt .= "{$medalha} *" . $curto($l) . "* — {$l['pontos']} pts";
        if ((int)$l['titulos'] > 0) $txt .= ' · ' . $l['titulos'] . '🏆';
        $txt .= "\n";
    }
    return rtrim($txt);
}

function wcClassificacao(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): string
{
    // Sem argumento, vale a liga do grupo: quem digita /classificacao no Chat
    // Off da RISE quer a RISE, não a ELITE. Só cai no padrão quando o grupo não
    // é de liga nenhuma (o principal, o Geral).
    $liga = wcNormalizarLiga($termo !== '' ? $termo : ($ligaDoGrupo ?: 'ELITE'));
    if (!$liga) return "Liga não reconhecida. Use ELITE, NEXT, RISE ou ROOKIE.";

    /* A ÚLTIMA CLASSIFICAÇÃO LANÇADA, e não a da temporada corrente.
       Uma temporada nova nasce sem classificação — ela só é lançada quando a
       regular termina. Perguntando pela corrente, o comando respondia "a
       ELITE ainda não tem classificação lançada na temporada 2" no dia
       seguinte à virada, escondendo a tabela da 1 que todo mundo queria ver.
       Quem pergunta a tabela quer a última que existe. */
    $temp = null;
    try {
        $st = $pdo->prepare("SELECT s.id, s.season_number
                               FROM seasons s
                              WHERE s.league = ?
                                AND EXISTS (SELECT 1 FROM season_standings ss WHERE ss.season_id = s.id)
                           ORDER BY s.id DESC LIMIT 1");
        $st->execute([$liga]);
        $temp = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        error_log('[wcClassificacao] ' . $e->getMessage());
    }
    if (!$temp) return "A {$liga} ainda não teve nenhuma classificação lançada.";

    // A classificação da FBA é uma ORDEM, não uma campanha: o admin lança os
    // times na posição final e é só isso que fica gravado. Vitórias e derrotas
    // não são cadastradas em lugar nenhum — por isso nem são lidas aqui, e a
    // ordenação é pela posição. (Com ORDER BY wins todo mundo empatava em 0 e
    // a tabela saía embaralhada, com "0-0" em cada linha.)
    //
    // A posição é DENTRO DA CONFERÊNCIA — existe um 1º no Leste e um 1º no
    // Oeste —, então a lista sai separada. Sem conferência gravada (liga que
    // não usa, ou lançamento antigo) cai numa lista só.
    $st = $pdo->prepare("
        SELECT s.position, COALESCE(s.conference, t.conference) AS conf,
               t.city, t.mascot, t.name
        FROM season_standings s JOIN teams t ON t.id = s.team_id
        WHERE s.season_id = ?
        ORDER BY s.position ASC, t.city ASC
    ");
    $st->execute([(int)$temp['id']]);
    $linhas = $st->fetchAll(PDO::FETCH_ASSOC);

    if (!$linhas) {
        return "A {$liga} ainda não tem classificação lançada na temporada {$temp['season_number']}.";
    }

    $porConf = [];
    foreach ($linhas as $l) {
        $c = strtoupper(trim((string)($l['conf'] ?? '')));
        $porConf[$c !== '' ? $c : 'UNICA'][] = $l;
    }

    $bloco = function (array $lista) {
        $t = '';
        foreach ($lista as $n => $l) {
            $pos = (int)($l['position'] ?? 0) ?: ($n + 1);
            $t .= str_pad((string)$pos, 2, ' ', STR_PAD_LEFT) . '. ' . wcNomeDoTime($l) . "\n";
        }
        return $t;
    };

    $txt = "*Classificação {$liga}* — temporada {$temp['season_number']}\n";
    if (count($porConf) === 1 && isset($porConf['UNICA'])) {
        $txt .= "\n" . $bloco($porConf['UNICA']);
    } else {
        foreach (['LESTE' => '🔵 Leste', 'OESTE' => '🔴 Oeste'] as $chave => $rotulo) {
            if (empty($porConf[$chave])) continue;
            $txt .= "\n*{$rotulo}*\n" . $bloco($porConf[$chave]);
        }
        // Conferência com nome fora do par Leste/Oeste não pode sumir da lista.
        foreach ($porConf as $chave => $lista) {
            if (in_array($chave, ['LESTE', 'OESTE'], true)) continue;
            $rotulo = $chave === 'UNICA' ? 'Sem conferência' : ucfirst(strtolower($chave));
            $txt .= "\n*{$rotulo}*\n" . $bloco($lista);
        }
    }
    return rtrim($txt);
}

/**
 * A 1ª rodada montada a partir da CLASSIFICAÇÃO — a fonte que nunca falta.
 *
 * Os confrontos de abertura não dependem de ninguém preencher nada: são as
 * seeds cruzadas, 1x8, 4x5, 3x6 e 2x7 em cada conferência. Assim que o admin
 * salva a classificação, eles existem.
 *
 * Isto é a rede de segurança do /playoffs. As outras duas fontes — o rascunho
 * e as séries registradas — dependem de uma gravação ter dado certo em outro
 * lugar; esta depende só da classificação, que é o próprio pré-requisito dos
 * playoffs. Sem ela o comando dizia "não tem playoffs ativo" com o
 * chaveamento montado na tela do admin, porque o rascunho tinha subido sem
 * ele. Aqui não há o que sincronizar.
 *
 * Vem sem vencedor e sem placar, que é a verdade: as séries ainda não foram
 * jogadas. Devolve null quando a temporada não tem classificação lançada.
 */
function wcChaveDaClassificacao(PDO $pdo, int $seasonId): ?array
{
    try {
        $st = $pdo->prepare("SELECT ss.team_id, ss.position,
                                    COALESCE(ss.conference, t.conference) AS conf
                               FROM season_standings ss
                               JOIN teams t ON t.id = ss.team_id
                              WHERE ss.season_id = ?
                           ORDER BY ss.position ASC");
        $st->execute([$seasonId]);
        $linhas = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return null;
    }
    if (!$linhas) return null;

    $porConf = ['LESTE' => [], 'OESTE' => []];
    foreach ($linhas as $r) {
        $c = strtoupper((string)($r['conf'] ?? ''));
        if (!isset($porConf[$c])) continue;      // conferência fora do par: sem chave
        $porConf[$c][(int)$r['position']] = (int)$r['team_id'];
    }

    $vazia = fn() => ['r1' => [], 'r2' => [], 'cf' => null];
    $chave = ['leste' => $vazia(), 'oeste' => $vazia(), 'final' => null];
    // A ordem dos pares é a do chaveamento, não a das seeds: é ela que faz os
    // vencedores se encontrarem certo na rodada seguinte.
    $pares = [[1, 8], [4, 5], [3, 6], [2, 7]];
    $achou = false;

    foreach (['LESTE' => 'leste', 'OESTE' => 'oeste'] as $conf => $lado) {
        foreach ($pares as [$a, $b]) {
            if (empty($porConf[$conf][$a]) || empty($porConf[$conf][$b])) continue;
            $chave[$lado]['r1'][] = [
                't1' => ['id' => $porConf[$conf][$a]], 's1' => $a,
                't2' => ['id' => $porConf[$conf][$b]], 's2' => $b,
            ];
            $achou = true;
        }
    }
    return $achou ? $chave : null;
}

/**
 * O chaveamento remontado a partir das séries JÁ REGISTRADAS.
 *
 * Depois do registro final o rascunho some, mas playoff_series guarda cada
 * série com os dois times, quem passou e em quantos jogos — dá pra reconstruir
 * a chave inteira de lá. Sem isto o /playoffs dizia "não tem playoffs ativo"
 * exatamente depois de a liga registrar os playoffs.
 *
 * As seeds saem de season_standings, que é a mesma fonte que decidiu os
 * confrontos. Devolve null quando não há série nenhuma gravada.
 */
function wcChaveDasSeries(PDO $pdo, int $seasonId): ?array
{
    try {
        $st = $pdo->prepare("SELECT fase, conferencia, team_a_id, team_b_id, winner_team_id, jogos
                               FROM playoff_series WHERE season_id = ? ORDER BY id");
        $st->execute([$seasonId]);
        $series = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return null;
    }
    if (!$series) return null;

    $seed = [];
    try {
        $stS = $pdo->prepare("SELECT team_id, position FROM season_standings WHERE season_id = ?");
        $stS->execute([$seasonId]);
        foreach ($stS->fetchAll(PDO::FETCH_ASSOC) as $r) $seed[(int)$r['team_id']] = (int)$r['position'];
    } catch (Throwable $e) { /* sem seed a linha sai sem o número, e tudo bem */ }

    $vazia = fn() => ['r1' => [], 'r2' => [], 'cf' => null];
    $chave = ['leste' => $vazia(), 'oeste' => $vazia(), 'final' => null];

    foreach ($series as $s) {
        $a = (int)$s['team_a_id'];
        $b = (int)$s['team_b_id'];
        $m = [
            't1' => ['id' => $a],
            't2' => ['id' => $b],
            'w'  => (string)(int)$s['winner_team_id'],
            'g'  => (int)$s['jogos'],
        ];
        if (isset($seed[$a])) $m['s1'] = $seed[$a];
        if (isset($seed[$b])) $m['s2'] = $seed[$b];

        if ($s['fase'] === 'final') { $chave['final'] = $m; continue; }
        $conf = strtoupper((string)$s['conferencia']) === 'OESTE' ? 'oeste' : 'leste';
        if ($s['fase'] === 'cf')      $chave[$conf]['cf'] = $m;
        elseif ($s['fase'] === 'r2')  $chave[$conf]['r2'][] = $m;
        else                          $chave[$conf]['r1'][] = $m;
    }

    // A 1ª rodada sai na ORDEM DO CHAVEAMENTO — 1x8, 4x5, 3x6, 2x7 —, que é a
    // ordem em que os vencedores se encontram na rodada seguinte. Não é a
    // ordem de gravação nem a das seeds: é a mesma que o rascunho preserva,
    // e as duas fontes precisam ler igual pra ninguém achar que mudou.
    $ordemChave = [1 => 0, 4 => 1, 3 => 2, 2 => 3];
    foreach (['leste', 'oeste'] as $c) {
        usort($chave[$c]['r1'], function ($x, $y) use ($ordemChave) {
            // Seed fora do padrão cai depois, ordenada por ela mesma.
            $px = $ordemChave[$x['s1'] ?? 0] ?? (90 + ($x['s1'] ?? 9));
            $py = $ordemChave[$y['s1'] ?? 0] ?? (90 + ($y['s1'] ?? 9));
            return $px <=> $py;
        });
    }
    return $chave;
}

/**
 * O chaveamento dos playoffs, como está agora.
 *
 * A fonte é o RASCUNHO do registro de pontuação (season_registro_rascunho):
 * é lá que o admin monta o chaveamento, jogo a jogo, enquanto as séries são
 * decididas. Ele nasce quando a classificação é salva e some quando a
 * pontuação é registrada — o que dá, de graça, a resposta certa nas duas
 * pontas: antes do fim da temporada regular não há playoffs, e depois do
 * registro eles acabaram.
 *
 * Não lê playoff_results nem playoff_series de propósito: essas tabelas só
 * são preenchidas no registro final, ou seja, quando já não há nada "atual"
 * pra mostrar.
 */
function wcPlayoffs(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): string
{
    $liga = wcNormalizarLiga($termo !== '' ? $termo : ($ligaDoGrupo ?: 'ELITE'));
    if (!$liga) return "Liga não reconhecida. Use ELITE, NEXT, RISE ou ROOKIE.";

    $temp = wcTemporadaAtiva($pdo, $liga);
    if (!$temp) return "A {$liga} ainda não tem temporada cadastrada.";
    $seasonId   = (int)$temp['id'];
    $numeroTemp = $temp['season_number'] ?? null;

    // O chaveamento vem de TRÊS lugares, nesta ordem — da informação mais
    // completa pra mais garantida:
    //
    //   1. O RASCUNHO do registro de pontuação: é onde ele mora enquanto o
    //      admin preenche as séries, com vencedores e placares. Vale mesmo
    //      antes de qualquer salvamento — é o que está na tela dele.
    //   2. playoff_series, onde ele fica DEPOIS do registro final — o rascunho
    //      é apagado nessa hora.
    //   3. A CLASSIFICAÇÃO, que dá os confrontos de abertura pelas seeds.
    //
    // A terceira existe porque as duas primeiras dependem de uma gravação ter
    // dado certo em outro lugar, e uma delas falhou calada: o rascunho subia
    // sem o chaveamento e o comando respondia "não tem playoffs ativo" com a
    // chave montada na tela do admin. A classificação é o próprio
    // pré-requisito dos playoffs — se ela existe, os confrontos existem.
    $chave = null;
    $encerrado = false;
    try {
        $st = $pdo->prepare("SELECT dados FROM season_registro_rascunho WHERE season_id = ?");
        $st->execute([$seasonId]);
        $bruto = $st->fetchColumn();
        // Basta o chaveamento estar lá. A `etapa` não é consultada de
        // propósito: ela é controle interno da tela do admin, e exigir que
        // estivesse em 'playoffs' só criava mais um jeito de o comando
        // recusar um chaveamento que existe e está certo.
        if ($bruto) {
            $d = json_decode((string)$bruto, true);
            if (is_array($d) && !empty($d['bracket'])) $chave = $d['bracket'];
        }
    } catch (Throwable $e) {
        // Tabela ainda não existe nesta instalação: só não há rascunho.
        $chave = null;
    }

    if (!$chave) {
        $chave = wcChaveDasSeries($pdo, $seasonId);
        $encerrado = (bool)$chave;
    }

    if (!$chave) {
        $chave = wcChaveDaClassificacao($pdo, $seasonId);
    }

    if (!$chave) {
        return "*Playoffs {$liga}*\n\nNão tem playoffs ativo agora."
             . "\nO chaveamento aparece aqui quando o admin salva a classificação da temporada regular.";
    }

    // SÓ A ALCUNHA, sem a cidade: "Alley Dogs" e não "Bed-Stuy Alley Dogs".
    // Numa chave são dezesseis nomes em confrontos de dois, e com a cidade
    // cada linha quebrava em duas na tela do celular — a lista dobrava de
    // altura pra dizer a mesma coisa. Dentro de uma liga a alcunha já
    // identifica o time sozinha.
    //
    // Os nomes vêm do banco, não do JSON: o rascunho guarda o nome como
    // estava quando o chaveamento foi montado, e time que mudou de nome no
    // meio dos playoffs apareceria com o antigo.
    $nomes = [];
    $stT = $pdo->prepare("SELECT id, city, name, mascot FROM teams WHERE league = ?");
    $stT->execute([$liga]);
    foreach ($stT->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $curto = trim((string)($t['name'] ?? ''));
        if ($curto === '') $curto = trim((string)($t['mascot'] ?? ''));
        if ($curto === '') $curto = wcNomeDoTime($t);   // último recurso
        $nomes[(int)$t['id']] = $curto;
    }
    $nomeDe = function ($time) use ($nomes) {
        $id = (int)($time['id'] ?? 0);
        if (isset($nomes[$id])) return $nomes[$id];
        // Time que saiu da liga depois do chaveamento montado: o nome do
        // rascunho ainda serve, e é melhor que um "?" no meio da chave.
        $doRascunho = trim((string)($time['name'] ?? ''));
        return $doRascunho !== '' ? $doRascunho : '?';
    };

    // Uma série numa linha. O placar não é digitado pelo admin: numa melhor
    // de 7 o vencedor sempre faz 4, então o número de jogos já diz 4-2.
    $linha = function ($m) use ($nomeDe) {
        // Confronto sem nenhum dos dois lados não vira linha — quem chama já
        // filtrou, e a fase inteira some quando não sobra nada.
        if (!is_array($m) || (empty($m['t1']) && empty($m['t2']))) return '';
        // Com um lado só (o outro ainda saindo da rodada anterior), mostra o
        // que já se sabe em vez de esconder a série inteira.
        $n1 = !empty($m['t1']) ? $nomeDe($m['t1']) : '_a definir_';
        $n2 = !empty($m['t2']) ? $nomeDe($m['t2']) : '_a definir_';

        // AS SEEDS VÃO PRAS PONTAS: a do primeiro antes do nome, a do segundo
        // DEPOIS. Assim "(1) Coyotes 4-2 Mooses (8)" deixa o miolo da linha só
        // pro resultado da série. Com as duas na frente, o placar ficava
        // espremido entre um nome e um parêntese e custava pra achar.
        //
        // A regra é POSICIONAL, não do time: quem aparece primeiro leva o
        // prefixo. Importa na linha de quem passou sem placar, que inverte a
        // ordem pra pôr o vencedor na frente.
        $pre = fn($s) => $s !== null ? "({$s}) " : '';
        $suf = fn($s) => $s !== null ? " ({$s})" : '';
        $sd1 = $m['s1'] ?? null;
        $sd2 = $m['s2'] ?? null;

        if (empty($m['t1']) || empty($m['t2'])) {
            return "   {$pre($sd1)}{$n1}  x  {$n2}{$suf($sd2)}\n";
        }

        $w = isset($m['w']) ? (string)$m['w'] : '';
        if ($w === '') return "   {$pre($sd1)}{$n1}  x  {$n2}{$suf($sd2)}\n";

        $venceuT1 = $w === (string)($m['t1']['id'] ?? '');
        $jogos = isset($m['g']) ? (int)$m['g'] : 0;

        // Sem o número de jogos marcado não há placar pra mostrar, e manter a
        // ordem t1 x t2 faria "Boston venceu *Miami*" quando quem passou foi
        // o Miami. Aí o vencedor vem primeiro, e a frase não tem como enganar.
        if ($jogos < 4 || $jogos > 7) {
            $venc = $venceuT1 ? $pre($sd1) . $n1 : $pre($sd2) . $n2;
            $perd = $venceuT1 ? $n2 . $suf($sd2) : $n1 . $suf($sd1);
            return "   ✅ *{$venc}* passou por {$perd}\n";
        }

        // Com o placar, a ordem do chaveamento é mantida e o 4 fica do lado
        // de quem venceu. Numa melhor de 7 o vencedor sempre faz 4, e o
        // número de jogos dá o resto — 6 jogos é 4-2.
        $a = $venceuT1 ? "*{$n1}*" : $n1;
        $b = $venceuT1 ? $n2 : "*{$n2}*";
        $meio = $venceuT1 ? ' 4-' . ($jogos - 4) . ' ' : ' ' . ($jogos - 4) . '-4 ';
        return "   ✅ {$pre($sd1)}{$a}{$meio}{$b}{$suf($sd2)}\n";
    };

    // FASE SÓ APARECE SE TIVER CONFRONTO.
    //
    // Antes cada fase vinha com o título e um "a definir" embaixo, e a
    // mensagem gastava metade da altura repetindo que a semi, a final de
    // conferência e a grande final ainda não existem — coisa que se sabe pelo
    // fato de a 1ª rodada estar em aberto. Fase sem nada é fase que não
    // aparece; ela entra sozinha quando o primeiro time chegar nela.
    $temTime = fn($m) => is_array($m) && (!empty($m['t1']) || !empty($m['t2']));

    $rodada = function ($rotulo, $jogos) use ($linha, $temTime) {
        $jogos = array_filter(is_array($jogos) ? $jogos : [], $temTime);
        if (!$jogos) return '';
        $t = "_{$rotulo}_\n";
        foreach ($jogos as $m) $t .= $linha($m);
        return $t;
    };

    // Conferência inteira vazia também some — é o caso de uma classificação
    // lançada só de um lado.
    $conf = function ($c, $rotulo) use ($rodada) {
        $corpo = $rodada('1ª rodada', $c['r1'] ?? [])
               . $rodada('Semifinal', $c['r2'] ?? [])
               . $rodada('Final de conferência', [$c['cf'] ?? null]);
        return $corpo === '' ? '' : "\n*{$rotulo}*\n" . $corpo;
    };

    $txt  = "🏆 *Playoffs {$liga}*" . ($numeroTemp ? " — temporada {$numeroTemp}" : '') . "\n";
    $txt .= $conf($chave['leste'] ?? [], '🔵 Leste');
    $txt .= $conf($chave['oeste'] ?? [], '🔴 Oeste');
    // A grande final segue a mesma regra: só entra quando tiver time nela.
    $final = $chave['final'] ?? null;
    if ($temTime($final)) $txt .= "\n*🏆 Grande final*\n" . $linha($final);

    if ($final && !empty($final['w'])) {
        $campeao = ((string)$final['w'] === (string)($final['t1']['id'] ?? ''))
            ? $nomeDe($final['t1']) : $nomeDe($final['t2']);
        $txt .= "\n🏅 *Campeão: {$campeao}*";
    } elseif ($encerrado) {
        // Veio das séries registradas mas sem final: o registro está lá, só
        // não fechou a Grande Final. Dizer "em andamento" seria mentira.
        $txt .= "\n_Playoffs registrados._";
    } else {
        $txt .= "\n_Playoffs em andamento._";
    }
    return $txt;
}

/**
 * O HISTÓRICO DA LIGA, por time: o que já foi conquistado e pontuado.
 *
 * Duas coisas que o elenco não conta. A pontuação é o `ranking_points` do
 * ciclo — a régua oficial da liga, a mesma do /ranking. A campanha vem da
 * ordem geral das últimas temporadas registradas (a do card Pontuação, que já
 * embute o quanto o time foi longe nos playoffs), com a temporada mais
 * recente pesando mais: o que o time fez ano passado diz mais do que o que ele
 * fez quatro anos atrás.
 *
 * Liga nova volta com tudo zerado e `tem_historico` falso — e aí quem chama
 * redistribui o peso, em vez de castigar todo mundo por igual.
 */
function wcHistoricoDaLiga(PDO $pdo, string $liga): array
{
    $out = ['times' => [], 'tem_historico' => false, 'temporadas' => [], 'ultimo_playoff' => 0];

    try {
        $temTitulos = (bool)$pdo->query("SHOW COLUMNS FROM teams LIKE 'ranking_titles'")->fetch();
        $colTitulos = $temTitulos ? 'COALESCE(t.ranking_titles,0)' : '0';
        $st = $pdo->prepare("SELECT t.id, COALESCE(t.ranking_points,0) pontos, {$colTitulos} titulos
                               FROM teams t WHERE t.league = ?");
        $st->execute([$liga]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $out['times'][(int)$t['id']] = [
                'pontos'   => (int)$t['pontos'],
                'titulos'  => (int)$t['titulos'],
                'campanha' => [],   // [ ['temporada'=>n, 'pos'=>1, 'de'=>30], ... ]
                'playoff'  => null, // até onde foi no último playoff ('champion', 'second_round'…)
            ];
        }
    } catch (Throwable $e) {
        error_log('[wcHistoricoDaLiga] pontos: ' . $e->getMessage());
        return $out;
    }

    // As quatro últimas temporadas COM classificação lançada. Quatro porque é
    // o que cabe num ciclo de liga sem virar arqueologia.
    try {
        $st = $pdo->prepare("SELECT s.id, s.season_number FROM seasons s
                              WHERE s.league = ?
                                AND EXISTS (SELECT 1 FROM season_standings ss WHERE ss.season_id = s.id)
                           ORDER BY s.season_number DESC, s.id DESC LIMIT 4");
        $st->execute([$liga]);
        $temporadas = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$temporadas) return $out;

        $ids = array_keys($out['times']);
        foreach ($temporadas as $s) {
            // A mesma ordem do card Pontuação, reconstruída da classificação —
            // é a função que as moedas da FA usam, então bot e site contam a
            // mesma história.
            $ordem = classificacaoGeralDaTemporada($pdo, (int)$s['id'], $ids);
            if (!$ordem) continue;
            $out['temporadas'][] = (int)$s['season_number'];
            $quantos = count($ordem);
            foreach ($ordem as $tid => $pos) {
                if (!isset($out['times'][$tid])) continue;
                $out['times'][$tid]['campanha'][] = [
                    'temporada' => (int)$s['season_number'],
                    'pos'       => (int)$pos,
                    'de'        => $quantos,
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('[wcHistoricoDaLiga] campanha: ' . $e->getMessage());
    }

    /* ATÉ ONDE CADA UM FOI NO ÚLTIMO PLAYOFF — a última temporada e nada
       antes. Campanha de duas temporadas atrás não diz nada sobre o time de
       hoje (pedido do Marcos, 10/11/2026: "os times mudam muito de uma pra
       outra"), e guardar a janela inteira só convidaria a usar o resto.
       @see wcComponentesDoPower, componente 'titulo' */
    try {
        if (!empty($temporadas)) {
            $ids4 = array_map(fn($x) => (int)$x['id'], $temporadas);
            $marcas = implode(',', array_fill(0, count($ids4), '?'));
            $st = $pdo->prepare("SELECT pr.team_id, pr.position, s.season_number
                                   FROM playoff_results pr
                                   JOIN seasons s ON s.id = pr.season_id
                                  WHERE pr.season_id IN ({$marcas})
                               ORDER BY s.season_number DESC");
            $st->execute($ids4);
            $linhas = $st->fetchAll(PDO::FETCH_ASSOC);
            // A última COM playoff lançado, que não é necessariamente a última
            // temporada: a que está rolando ainda não tem chaveamento fechado.
            $ultima = $linhas ? (int)$linhas[0]['season_number'] : 0;
            $out['ultimo_playoff'] = $ultima;
            foreach ($linhas as $r) {
                if ((int)$r['season_number'] !== $ultima) continue;
                $tid = (int)$r['team_id'];
                if (!isset($out['times'][$tid])) continue;
                $out['times'][$tid]['playoff'] = (string)$r['position'];
            }
        }
    } catch (Throwable $e) {
        error_log('[wcHistoricoDaLiga] playoff: ' . $e->getMessage());
    }

    foreach ($out['times'] as $t) {
        if ($t['pontos'] > 0 || $t['campanha']) { $out['tem_historico'] = true; break; }
    }
    return $out;
}

/** Nota de 0 a 100, sem estourar pra nenhum dos lados. */
function wcNota0a100(float $v): float { return max(0.0, min(100.0, $v)); }

/**
 * Os cinco pedaços da nota de um time, cada um de 0 a 100.
 *
 * Antes o power ranking era só OVR com um tempero de idade. Agora ele responde
 * a pergunta inteira: que elenco é esse, tem astro, em que fase da vida está,
 * o que já pontuou e até onde chegou. Cada pedaço vem com a frase que explica
 * o número — sem isso o GM vê "72" e não tem como discordar com argumento.
 *
 * @param array $ctx ['maxForca','minForca','maxPontos'] — a escala da liga
 */
function wcComponentesDoPower(array $elenco, float $forca, array $hist, array $ctx,
                              array $peCtx = [], ?array $divisao = null): array
{
    $rotacao = array_values(array_filter($elenco, function ($p) {
        $r = trim((string)($p['role'] ?? ''));
        return $r === 'Titular' || $r === 'Banco';
    }));
    usort($rotacao, fn($a, $b) => (int)$b['ovr'] <=> (int)$a['ovr']);
    $oito = array_slice($rotacao, 0, 8);

    /* ASTRO NÃO É QUEM TEM OVR ALTO, é quem joga como astro. A contagem
       passa a usar a nota do jogador — OVR corrigido pelas letras na
       posição e pelo que ele produziu —, devolvida à escala de OVR pra
       que "85+" e "90+" continuem querendo dizer o que a liga entende.
       Um 91 de ficha fraca que joga pouco deixa de contar como craque;
       um 88 que carrega o time passa a contar. @see power_elenco.php */
    $ovrs = array_map(fn($p) => peEquivalenteOvr(peNotaDoJogador($p, $peCtx), $peCtx), $oito);
    $teto = $ovrs ? max($ovrs) : 0;
    $n90  = count(array_filter($ovrs, fn($o) => $o >= 90));
    $n85  = count(array_filter($ovrs, fn($o) => $o >= 85));
    $mediaOvr = $ovrs ? array_sum($ovrs) / count($ovrs) : 0;

    // ELENCO: a força do /confronto, posta na régua da própria liga. Escala
    // absoluta não serviria — 82 de média é elenco médio na ELITE e time
    // dominante na ROOKIE.
    $faixa = max(1.0, $ctx['maxForca'] - $ctx['minForca']);
    $elencoNota = wcNota0a100(35 + (($forca - $ctx['minForca']) / $faixa) * 65);

    // ASTROS: o teto manda, porque é quem decide série de playoff. A
    // quantidade entra depois — dois de 90 valem mais que um, mas não o dobro.
    $astrosNota = wcNota0a100(
        (($teto - 72) / 24) * 70
        + min(1.0, $n85 / 3) * 20
        + min(1.0, $n90 / 2) * 10
    );

    $idades = array_filter(array_map(fn($p) => (int)($p['age'] ?? 0), $oito));
    $mediaIdade = $idades ? array_sum($idades) / count($idades) : 0;
    // IDADE: 25 e meio é o pico da janela. Cada ano fora disso tira 9 pontos,
    // pros dois lados — elenco cru também custa, só que custa menos adiante.
    $idadeNota = $mediaIdade > 0 ? wcNota0a100(100 - abs($mediaIdade - 25.5) * 9) : 50.0;

    /* PONTUAÇÃO: quanto o time já fez no ciclo, medido contra o líder.
       Começa em 20, e não em 0: quem não pontuou ainda perde os 80 de cima,
       o que já é castigo suficiente. Zerar de vez fazia o time que acabou de
       montar elenco pesado despencar vinte posições por um passado que ele
       não tem mais — e power ranking é sobre agora. */
    $pontos = (int)($hist['pontos'] ?? 0);
    $pontosNota = $ctx['maxPontos'] > 0
        ? wcNota0a100(20 + ($pontos / $ctx['maxPontos']) * 80) : 50.0;

    // CAMPANHA: posição geral de cada temporada virada em nota, com a mais
    // recente pesando 4 e a mais velha 1. Título soma por cima, com teto —
    // dinastia antiga não pode carregar elenco que hoje não existe mais.
    $campanha = $hist['campanha'] ?? [];
    $campanhaNota = 50.0;
    if ($campanha) {
        $soma = 0.0; $pesos = 0.0; $peso = 4.0;
        foreach ($campanha as $c) {
            $de = max(2, (int)$c['de']);
            $soma  += (100 - (((int)$c['pos'] - 1) / ($de - 1)) * 100) * $peso;
            $pesos += $peso;
            $peso = max(1.0, $peso - 1.0);
        }
        // Mesmo piso da pontuação, pela mesma razão: o lanterna do ano
        // passado não vale zero se hoje ele tem time.
        $campanhaNota = wcNota0a100(
            20 + ($soma / max(1.0, $pesos)) * 0.8 + min(15, (int)($hist['titulos'] ?? 0) * 6)
        );
    }

    /* A COERÊNCIA DO QUINTETO. Cinco craques que não se encaixam perdem
       pra cinco bons que se encaixam, e nenhuma média de OVR mostra
       isso. Mede duas coisas: se eles jogam o mesmo jogo (a nota do
       melhor sistema do time) e se cobrem a quadra — três alas e nenhum
       armador é um problema que o resto da conta não vê.
       @see peCoerencia */
    $coerencia = peCoerencia(wcQuintetoTitular($rotacao));

    /* ATÉ ONDE FOI NO ÚLTIMO PLAYOFF — SÓ OS OITO DAS SEMIS CONTAM.
       O campeão em exercício aparecia no meio da tabela como se nada tivesse
       acontecido (o Buffalo Blues, bicampeão, era 2º da própria divisão). Mas
       a régua é dele e para cedo: "pra time em tank não importa, somente pros
       8 que chegaram nas semis" (10/11/2026).

       E são OITO MESMO: dos 16 que entram no playoff da ELITE, 8 caem na
       primeira rodada e 8 passam — 4 eliminados nas semis de conferência, 2
       nas finais de conferência, o vice e o campeão.

       Quem caiu na primeira rodada fica igual a quem nem foi: 50, o neutro.
       Não é castigo, é ausência de crédito — e é o que faz o componente
       sumir pra quem está em reconstrução, que era o ponto.

       SÓ A ÚLTIMA TEMPORADA. Campanha de duas atrás não diz nada sobre o
       elenco de hoje, e manter janela longa fazia dinastia velha carregar
       time que já foi desmontado. */
    $escadaDoPlayoff = [
        'champion'         => 100.0,
        'runner_up'        => 85.0,
        'conference_final' => 70.0,
        'second_round'     => 60.0,   // eliminado NAS semis: já é um dos oito
    ];
    $frasesDoPlayoff = [
        'champion'         => 'campeão na última',
        'runner_up'        => 'vice na última',
        'conference_final' => 'final de conferência',
        'second_round'     => 'chegou às semis',
    ];
    $playoff = (string)($hist['playoff'] ?? '');
    $tituloNota = $escadaDoPlayoff[$playoff] ?? 50.0;
    $tituloTxt  = $frasesDoPlayoff[$playoff] ?? 'não passou da 1ª rodada';

    /* DIVISÃO: contra quem ele joga mais vezes. Vem pronta de wcFichasDeForca,
       que é quem enxerga a liga inteira — aqui dentro só dá pra ver um time.
       Liga sem divisão (tudo menos a ELITE) entra neutra, em 50, e aí o
       componente não mexe na ordem de ninguém. */
    $divisaoNota = $divisao['nota'] ?? 50.0;
    $divisaoTxt  = $divisao['txt'] ?? 'liga sem divisão';

    return [
        'elenco'    => ['nota' => $elencoNota, 'txt' => sprintf('ovr médio %.0f, teto %.0f', $mediaOvr, $teto)],
        'divisao'   => ['nota' => $divisaoNota, 'txt' => $divisaoTxt],
        'titulo'    => ['nota' => $tituloNota,  'txt' => $tituloTxt],
        'astros'    => ['nota' => $astrosNota, 'txt' => $n90 || $n85
                            ? trim(($n90 ? "{$n90} de 90+" : '') . ($n90 && $n85 > $n90 ? ', ' : '')
                                 . ($n85 > $n90 ? ($n85 - $n90) . ' de 85+' : ''))
                            : 'nenhum de 85+'],
        'idade'     => ['nota' => $idadeNota, 'txt' => $mediaIdade > 0
                            ? number_format($mediaIdade, 1, ',', '') . ' anos de média'
                            : 'sem idade cadastrada'],
        'pontuacao' => ['nota' => $pontosNota, 'txt' => $pontos . ' pts no ranking'],
        'campanha'  => ['nota' => $campanhaNota, 'txt' => $campanha
                            ? wcResumoDeCampanha($campanha, (int)($hist['titulos'] ?? 0))
                            : 'sem temporada registrada'],
        'coerencia' => ['nota' => $coerencia['nota'], 'txt' => $coerencia['txt']],
    ];
}

/** "3º, 1º e 12º nas últimas" — a campanha em uma frase curta. */
function wcResumoDeCampanha(array $campanha, int $titulos): string
{
    $partes = array_map(fn($c) => $c['pos'] . 'º', array_slice($campanha, 0, 3));
    $txt = implode(', ', $partes) . (count($campanha) > 1 ? ' nas últimas' : ' na última');
    if ($titulos > 0) $txt .= ' · ' . $titulos . '🏆';
    return $txt;
}

/**
 * A nota final: os cinco pedaços com o peso de cada um.
 *
 * Elenco manda, porque é o que joga a temporada que vem. Campanha vem em
 * seguida — ganhar é prova, e prova vale mais que projeção. Idade pesa pouco
 * de propósito: ela já está embutida na força do elenco, e contar duas vezes
 * faria um time velho e bom despencar sem motivo.
 *
 * Sem histórico na liga, os pesos de pontuação e campanha voltam pro elenco e
 * pros astros — liga recém-criada não tem passado pra cobrar de ninguém.
 */
function wcNotaDePower(array $comp, bool $temHistorico): float
{
    /* ── A NOTA É DO ELENCO, E SÓ ─────────────────────────────────────
       Pedido do Marcos (18/10/2026): "o ranking e os últimos não definem
       muito a força, ajustar pra focar mais no elenco titular, banco e
       os principais jogadores do time em si e deixar o resto de fora".

       Ele tem razão sobre o que a conta media. Pontuação e campanha são
       RESULTADO, não força: o time que vendeu tudo em julho continuava
       alto por causa de um título de duas temporadas atrás, e quem
       acabou de montar elenco pesado começava abaixo por um passado que
       não é mais dele. Eram 35% da nota decididos por coisas que já
       aconteceram.

       A IDADE SAIU JUNTO, e por outro motivo: ela já estava dentro do
       elenco. O wcForcaDoTime soma juventude e desconta veterania antes
       de devolver o número, então contá-la de novo como componente
       separado era pagar duas vezes pelo mesmo elenco jovem.

       Sobram os dois que respondem "quem é mais forte hoje": o elenco
       (titulares + os três melhores do banco, com idade dentro) e os
       astros (o teto e quantos 85+/90+). O `$temHistorico` deixa de
       mudar a conta — com ou sem temporada registrada, a régua é a
       mesma. @see wcForcaDoTime, wcComponentesDoPower */
    /* 10/11/2026 — A PERGUNTA DO COMANDO MUDOU. O Marcos disse que o /power e
       o /powerc são a previsão de ONDE O TIME VAI TERMINAR, e não só quem tem
       o elenco mais forte hoje. Previsão tem que olhar duas coisas que o
       elenco não conta:

       DIVISÃO, porque é contra ela que o time joga mais vezes na temporada —
       a mesma campanha rende mais num grupo macio do que num duro.

       O ÚLTIMO PLAYOFF, porque o campeão em exercício aparecia no meio da
       tabela como se nada tivesse acontecido — e só pros OITO QUE CHEGARAM
       ÀS SEMIS, que é onde a régua dele para: "pra time em tank não importa".
       Quem caiu na primeira rodada fica no neutro, igual a quem nem foi.

       Os dois entram com peso pequeno (7% o playoff, 3% a divisão), e isso
       também é pedido dele: "nada demais, pq os times mudam muito de uma pra
       outra". Juntos movem uns poucos pontos de nota — o bastante pra
       desempatar vizinhos, longe do bastante pra levantar time ruim de
       divisão fraca. A primeira calibragem deu 6% à divisão e errou: o
       Atlanta Slimmers, com 11 pontos de elenco a mais que o Blues, caía
       atrás dele só por estar numa divisão dura.

       Pontuação, campanha e idade seguem FORA, como em 18/10/2026: são
       resultado acumulado, e o elenco já carrega a idade dentro.
       @see wcComponentesDoPower */
    $pesos = ['elenco' => 0.55, 'astros' => 0.22, 'coerencia' => 0.13,
              'titulo' => 0.07, 'divisao' => 0.03];

    $total = 0.0;
    foreach ($pesos as $k => $p) $total += ($comp[$k]['nota'] ?? 50.0) * $p;
    return round($total, 1);
}

/**
 * As fichas de força de uma liga, prontas pra ordenar.
 *
 * Serve aos dois power rankings — o da liga inteira e o por conferência — pra
 * que os dois deem a MESMA resposta sobre o mesmo time.
 *
 * Devolve null quando a liga não existe ou não tem quinteto montado; a
 * mensagem de erro fica com quem chamou, que sabe o nome do próprio comando.
 */
function wcFichasDeForca(PDO $pdo, string $liga): ?array
{
    /* A DIVISÃO VEM JUNTO, e hoje só a ELITE tem uma. O LEFT JOIN é o que
       permite isso: nas outras três ligas division_id é nulo e as colunas
       voltam vazias, sem precisar de uma consulta diferente por liga.
       @see wcDivisoes */
    $st = $pdo->prepare("SELECT t.id, t.city, t.name, t.mascot, t.conference,
                                d.name AS divisao, d.importance AS divisao_ordem
                           FROM teams t
                      LEFT JOIN divisions d ON d.id = t.division_id
                          WHERE t.league = ?");
    $st->execute([$liga]);
    $times = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$times) return null;

    // Um SELECT pro elenco da liga inteira. Um por time seriam 32 idas ao
    // banco só pra montar uma mensagem.
    /* AS LETRAS E O DESEMPENHO VÊM JUNTO. A nota de cada jogador deixou
       de ser só o OVR (pedido do Marcos, 18/10/2026), e as duas correções
       saem daqui: as colunas `skill_*` e a última temporada FECHADA.

       A temporada é a última `completed` da edição ativa — a que está
       rolando tem estatística pela metade, e meia temporada julgada como
       inteira castiga quem joga desde o começo.
       @see backend/power_elenco.php */
    $ovrCol = wcColunaOvr($pdo);
    $lug = wcColLugar($pdo);
    $st = $pdo->prepare("
        SELECT p.id, p.team_id, p.name, p.position, p.secondary_position{$lug},
               p.role, p.age, p.{$ovrCol} AS ovr, " . sistemaColunasSql('p') . ",
               ps.games AS pe_games, ps.pts_pg AS pe_pts, ps.reb_pg AS pe_reb,
               ps.ast_pg AS pe_ast, ps.stl_pg AS pe_stl, ps.blk_pg AS pe_blk
          FROM players p
          JOIN teams t ON t.id = p.team_id
     LEFT JOIN player_season_stats ps
            ON ps.player_id = p.id AND ps.season_id = (
                 SELECT s.id FROM seasons s
                   JOIN sprints sp ON sp.id = s.sprint_id AND sp.status = 'active'
                  WHERE s.league = t.league AND s.status = 'completed'
               ORDER BY s.start_date DESC LIMIT 1)
         WHERE t.league = ?
      ORDER BY p.{$ovrCol} DESC");
    $st->execute([$liga]);
    $porTime = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $porTime[(int)$p['team_id']][] = $p;

    /* O percentil de desempenho compara o jogador com a liga dele, então
       a lista de produções é montada uma vez, aqui. */
    $peCtx = peContextoDaLiga($porTime);

    /* O posto na tabela, quando a temporada já existe. Vitórias e derrotas
       saíram: elas não são cadastradas, então vinham 0-0 pra liga inteira.

       SÃO DOIS POSTOS, e cada lista usa o seu: `position` é a colocação
       dentro da CONFERÊNCIA e `overall_position` é a geral da liga. O
       ranking da liga inteira mostrava a da conferência, e a lista saía com
       três "1º na tabela" em posições diferentes — número certo, pergunta
       errada. */
    $postoConf = [];
    $postoGeral = [];
    if ($temp = wcTemporadaAtiva($pdo, $liga)) {
        $st = $pdo->prepare("SELECT team_id, position, overall_position
                               FROM season_standings WHERE season_id = ?");
        $st->execute([(int)$temp['id']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            if ($l['position'] !== null)         $postoConf[(int)$l['team_id']]  = (int)$l['position'];
            if ($l['overall_position'] !== null) $postoGeral[(int)$l['team_id']] = (int)$l['overall_position'];
        }
    }

    /* A nota deixou de ser só o elenco. A força continua sendo a espinha —
       e continua idêntica à do /confronto —, mas agora ela entra numa conta
       com astros, idade, pontuação e campanha. Por isso a escala da liga
       (maior e menor força, maior pontuação) é medida antes: cada time é
       comparado com os vizinhos dele, não com uma régua inventada. */
    $hist  = wcHistoricoDaLiga($pdo, $liga);
    $forcas = [];
    foreach ($times as $t) {
        $f = wcForcaDoTime($porTime[(int)$t['id']] ?? [], $peCtx);
        if ($f > 0) $forcas[(int)$t['id']] = $f;
    }
    if (!$forcas) return null;

    $ctx = [
        'maxForca'  => max($forcas),
        'minForca'  => min($forcas),
        'maxPontos' => max(array_map(fn($h) => (int)$h['pontos'], $hist['times'] ?: [['pontos' => 0]])),
    ];

    /* QUÃO DURA É A DIVISÃO DE CADA UM — medida pelos ADVERSÁRIOS dele, nunca
       incluindo ele mesmo. Incluir seria fazer o time forte se penalizar pela
       própria força, e a pergunta aqui é outra: o que ele tem pela frente.

       A escala sai das próprias médias da liga (a mais macia vira 100, a mais
       dura vira 0), e não da faixa de força individual: médias variam bem
       menos que times, e normalizar pela faixa dos times achataria tudo em
       torno de 50. Liga sem divisão fica sem entrada e o componente entra
       neutro. @see wcComponentesDoPower */
    $mediaRival = [];
    $porDivisao = [];
    foreach ($times as $t) {
        $id = (int)$t['id'];
        if (!isset($forcas[$id]) || empty($t['divisao'])) continue;
        $porDivisao[$t['divisao']][] = $id;
    }
    foreach ($porDivisao as $ids) {
        foreach ($ids as $id) {
            $rivais = array_values(array_diff($ids, [$id]));
            if (!$rivais) continue;                       // divisão de um time só
            $mediaRival[$id] = array_sum(array_map(fn($r) => $forcas[$r], $rivais)) / count($rivais);
        }
    }
    $minRival = $mediaRival ? min($mediaRival) : 0.0;
    $faixaRival = $mediaRival ? max(1e-6, max($mediaRival) - $minRival) : 1.0;

    $fichas = [];
    foreach ($times as $t) {
        $id = (int)$t['id'];
        if (!isset($forcas[$id])) continue;              // sem quinteto montado

        $divisao = null;
        if (isset($mediaRival[$id])) {
            $nota = wcNota0a100(100 - (($mediaRival[$id] - $minRival) / $faixaRival) * 100);
            $divisao = [
                'nota' => $nota,
                'txt'  => $t['divisao'] . ' · ' . ($nota >= 66 ? 'rivais fracos'
                                                : ($nota >= 34 ? 'rivais na média' : 'divisão dura')),
            ];
        }

        $comp = wcComponentesDoPower(
            $porTime[$id] ?? [],
            $forcas[$id],
            $hist['times'][$id] ?? ['pontos' => 0, 'titulos' => 0, 'campanha' => [], 'playoff' => null],
            $ctx,
            $peCtx,
            $divisao
        );
        $fichas[] = [
            'id'         => $id,
            'nome'       => wcNomeDoTime($t),
            'curto'      => trim((string)($t['name'] ?? '')) ?: wcNomeDoTime($t),
            'forca'      => $forcas[$id],
            'nota'       => wcNotaDePower($comp, $hist['tem_historico']),
            'comp'       => $comp,
            'historico'  => $hist['tem_historico'],
            // `posto` segue sendo o da conferência (é o que a ficha e o
            // /confronto já mostravam); `posto_geral` é o da liga inteira.
            'posto'       => $postoConf[$id] ?? null,
            'posto_geral' => $postoGeral[$id] ?? null,
            'conferencia' => $t['conference'] ?: null,
            'divisao'       => $t['divisao'] ?: null,
            'divisao_ordem' => $t['divisao_ordem'] !== null ? (int)$t['divisao_ordem'] : null,
        ];
    }
    if (!$fichas) return null;

    usort($fichas, fn($a, $b) => ($b['nota'] <=> $a['nota']) ?: ($b['forca'] <=> $a['forca']));
    return $fichas;
}

/**
 * A linha de um time no power ranking: medalha, nome e posto na tabela.
 *
 * A NOTA NÃO APARECE AQUI de propósito. Ela existe, é o que ordena a lista, e
 * sai inteira no /power <time> — mas no grupo o número vira discussão sobre o
 * número ("por que 81,0 e não 83?") em vez de discussão sobre a ordem, que é
 * o que o comando tem a dizer.
 *
 * O posto da tabela fica: ao lado da posição, ele mostra de um relance quem
 * está rendendo acima do elenco e quem está devendo.
 */
function wcLinhaDePower(array $f, int $posicao, bool $geral = true, bool $comPosto = true): string
{
    $medalha = [1 => '🥇', 2 => '🥈', 3 => '🥉'][$posicao] ?? ($posicao . '.');

    /* O POSTO TEM QUE SER DA MESMA TABELA QUE A LISTA.
       Na lista da liga inteira vale a colocação geral; na lista por
       conferência, a da conferência. Misturar as duas põe três "1º na tabela"
       em posições diferentes da mesma lista. Sem a geral lançada, cai na da
       conferência — melhor um posto certo de outra régua do que nenhum. */
    $posto = $geral ? ($f['posto_geral'] ?? $f['posto'] ?? null) : ($f['posto'] ?? null);
    /* $comPosto = false tira o "(Nº na tabela)": o /powerc não mostra mais onde
       o time está na tabela (pedido do Marcos, 05/11/2026). O /power segue com ele. */
    $cauda = ($comPosto && $posto) ? " _({$posto}º na tabela)_" : '';
    return "{$medalha} *{$f['nome']}*{$cauda}\n";
}

/** Barra de oito blocos: o número visto de longe, sem precisar comparar. */
function wcBarraDeNota(float $nota): string
{
    $cheios = (int)round(wcNota0a100($nota) / 12.5);
    return str_repeat('█', $cheios) . str_repeat('░', 8 - $cheios);
}

/**
 * /power <time> — a ficha, quando a lista não basta.
 *
 * A lista responde "quem é o melhor"; ela não responde "por que eu estou
 * atrás dele". Aqui cada pedaço aparece com nota, barra e a frase que explica
 * o número, mais a posição do time em cada um deles dentro da liga — é o que
 * transforma discussão de grupo em argumento.
 */
function wcPowerDoTime(PDO $pdo, array $time): string
{
    $liga = (string)$time['league'];
    $fichas = wcFichasDeForca($pdo, $liga);
    if (!$fichas) return "Os times da {$liga} ainda não têm quinteto montado.";

    $eu = null; $posicao = 0;
    foreach ($fichas as $i => $f) {
        if ((int)$f['id'] === (int)$time['id']) { $eu = $f; $posicao = $i + 1; break; }
    }
    if (!$eu) return wcNomeDoTime($time) . " ainda não tem quinteto montado.";

    /* Os que entram na nota, na ordem do peso. Idade, pontuação e campanha
       seguem fora: barra que não move o número é enfeite que faz o leitor
       procurar a conta errada. @see wcNotaDePower */
    /* O TÍTULO NÃO TEM BARRA, de propósito (pedido do Marcos, 10/11/2026:
       "acho que nem aparecer, deve ser algo que fique mais oculto em si").
       Ele entra na nota e fica fora da lista: a campanha passada não é
       atributo do time, é um ajuste fino, e dar a ela uma barra do mesmo
       tamanho das outras faria o GM discutir o 7% em vez do elenco. */
    $rotulos = [
        'elenco'    => 'Elenco',
        'astros'    => 'Astros',
        'coerencia' => 'Encaixe',
        'divisao'   => 'Divisão',
    ];

    $txt = "*{$eu['nome']}*\n_Power {$liga}: "
         . number_format((float)$eu['nota'], 1, ',', '') . " · {$posicao}º de " . count($fichas) . "_\n";
    if ($eu['posto']) $txt .= "_Tabela: {$eu['posto']}º_\n";
    $txt .= "\n";

    foreach ($rotulos as $chave => $rotulo) {
        $c = $eu['comp'][$chave];

        // Onde ele está NESTE pedaço: a nota sozinha não diz se 72 é bom.
        $melhores = 1;
        foreach ($fichas as $f) if ($f['comp'][$chave]['nota'] > $c['nota'] + 0.001) $melhores++;

        $txt .= sprintf("%s %s %d\n   _%s · %dº da liga_\n",
            wcBarraDeNota((float)$c['nota']), $rotulo, (int)round($c['nota']), $c['txt'], $melhores);
    }

    /* Sem rodapé explicando a conta (pedido do Marcos, 25/11/2026). A ficha é
       pra ser lida de relance no celular, e seis linhas de metodologia embaixo
       de quatro barras invertem o peso da mensagem. @see wcNotaDePower */
    return rtrim($txt);
}

/**
 * /power — os mais fortes da liga do grupo, ou a ficha de um time.
 *
 * A nota sai de duas coisas: o ELENCO (a mesma força do /confronto —
 * titulares, os três melhores do banco e a idade dentro) e os ASTROS (o
 * teto de OVR e quantos 85+ e 90+). Pontuação no ranking e campanha das
 * últimas temporadas saíram em 18/10/2026: são resultado, não força, e
 * decidiam 35% de um número que existe pra responder quem está melhor
 * AGORA.
 *
 * Com um nome de time no lugar da liga, abre a ficha daquele time.
 */
function wcPowerRanking(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): string
{
    $termo = trim($termo);
    $liga = wcNormalizarLiga($termo !== '' ? $termo : ($ligaDoGrupo ?: 'ELITE'));

    /* Não era liga? Provavelmente é time. Tentar resolver ANTES de reclamar
       evita a resposta boba de "liga não reconhecida" pra quem digitou
       /power Lakers, que é o uso mais natural do comando. */
    if (!$liga && $termo !== '') {
        [$time, $erro] = wcResolverTime($pdo, $termo, $ligaDoGrupo);
        if ($time) return wcPowerDoTime($pdo, $time);
        return $erro ?: "Não reconheci \"{$termo}\" como liga nem como time.";
    }
    if (!$liga) return "Liga não reconhecida. Use ELITE, NEXT, RISE ou ROOKIE.";

    $fichas = wcFichasDeForca($pdo, $liga);
    if (!$fichas) return "Os times da {$liga} ainda não têm quinteto montado.";

    // A liga inteira, não um top 10: quem está em 24º também quer se achar
    // na lista, e é justamente quem mais procura.
    /* O subtitulo diz de que a nota e feita; com a conta mudada, dizer
       "pontuacao e campanha" seria mandar o leitor procurar peso que nao
       existe mais. @see wcNotaDePower */
    $sub = 'elenco, astros e encaixe, com um tanto de divisão e do último playoff';
    $txt = "*Power Ranking {$liga}*\n_{$sub}_\n\n";
    foreach ($fichas as $i => $f) $txt .= wcLinhaDePower($f, $i + 1, true);
    return rtrim($txt) . "\n\n_/power " . mb_strtolower($fichas[0]['curto']) . " abre a ficha do time._";
}

/**
 * /powerc — o mesmo power ranking, separado por conferência.
 *
 * Existe porque a disputa que importa é dentro da conferência: numa liga de
 * 32 times, o quinto mais forte da liga pode ser o segundo do Leste, e é esse
 * número que decide o chaveamento. O posto na tabela vem ao lado justamente
 * pra mostrar a diferença entre o que o elenco vale e onde ele chegou.
 *
 * Time sem conferência definida cai num bloco à parte em vez de sumir — é o
 * caso da ROOKIE, que ainda está se organizando.
 */
/**
 * /aceitar CODIGO e /recusar CODIGO — a decisão do dono, pelo WhatsApp.
 *
 * O código vem na própria mensagem da proposta. Sem ele o comando seria
 * ambíguo: o GM pode ter dois leilões abertos, ou responder depois que a
 * próxima proposta já chegou — e "aceitar" sem dizer o quê acertaria a
 * errada exatamente quando mais importa.
 *
 * Aceitar aqui é a MESMA escolha provisória do app: nada muda de time
 * agora, e uma proposta melhor ainda pode tomar o lugar.
 */
function wcDecidirPropostaDeLeilao(PDO $pdo, string $cmd, string $arg, string $deQuem): string
{
    require_once __DIR__ . '/../backend/leilao_bot.php';
    leilaoBotGarantirTabela($pdo);

    $codigo = mb_strtoupper(trim(preg_replace('/[^A-Za-z0-9]/', '', $arg)));
    if ($codigo === '') {
        return "Falta o código. Ele vem na mensagem da proposta — tipo */aceitar B47*.";
    }

    $digitos = preg_replace('/\\D+/', '', explode('@', $deQuem)[0] ?? '');
    if (strlen($digitos) < 8 || str_contains($deQuem, '@lid')) {
        return "Não consigo confirmar seu número por aqui, então não posso decidir por você. Responda no privado do bot, ou decida pelo site.";
    }

    $st = $pdo->prepare("SELECT f.id, f.proposta_id, f.leilao_id, f.dono_user_id, f.status,
                                lp.status AS status_proposta, u.phone
                         FROM leilao_bot_fila f
                         JOIN leilao_propostas lp ON lp.id = f.proposta_id
                         JOIN users u ON u.id = f.dono_user_id
                         WHERE f.codigo = ? AND f.status IN ('aguardando','na_vez')
                         ORDER BY f.id DESC LIMIT 1");
    $st->execute([$codigo]);
    $linha = $st->fetch(PDO::FETCH_ASSOC);
    if (!$linha) {
        return "Não achei nenhuma proposta com o código *{$codigo}* esperando resposta. Ou já foi decidida, ou o leilão fechou.";
    }

    // O código é curto de propósito; a conferência do dono é que impede
    // alguém acertar um código no chute e decidir o leilão dos outros.
    $doDono = preg_replace('/\\D+/', '', (string)$linha['phone']);
    $bate = $doDono === $digitos
         || (strlen($doDono) >= 8 && substr($doDono, -8) === substr($digitos, -8));
    if (!$bate) {
        return "Essa proposta não é sua pra decidir.";
    }

    if (($linha['status_proposta'] ?? '') !== 'pendente') {
        leilaoBotDescartarProposta($pdo, (int)$linha['proposta_id']);
        return "Essa proposta já foi decidida (está como *{$linha['status_proposta']}*).";
    }

    // A decisão passa pelas mesmas funções do site — regra de negócio numa
    // porta só: quem decide pelo WhatsApp não escapa de nenhuma validação.
    // is_admin=true aqui porque o dono já foi conferido pelo telefone acima.
    require_once __DIR__ . '/../backend/leilao_decisao.php';
    $corpo = ['proposta_id' => (int)$linha['proposta_id']];
    $resposta = $cmd === 'aceitar'
        ? leilaoDecidirAceitar($pdo, $corpo, null, true)
        : leilaoDecidirRecusar($pdo, $corpo, null, true);

    if (empty($resposta['success'])) {
        return "Não deu pra " . ($cmd === 'aceitar' ? 'aceitar' : 'recusar') . ": "
             . ($resposta['error'] ?? 'erro inesperado') . ".";
    }

    leilaoBotDescartarProposta($pdo, (int)$linha['proposta_id']);

    $restam = (int)$pdo->query("SELECT COUNT(*) FROM leilao_bot_fila
                                WHERE dono_user_id = " . (int)$linha['dono_user_id'] . "
                                  AND status = 'aguardando'")->fetchColumn();
    $cauda = $restam > 0
        ? "\nMando a próxima em instantes — ainda tem {$restam}."
        : "\nEra a última da fila por enquanto.";

    return $cmd === 'aceitar'
        ? "✅ Escolhida. _Por enquanto_ é ela que leva o jogador — se vier proposta melhor até o fim do prazo, você troca aceitando a nova." . $cauda
        : "❌ Recusada." . $cauda;
}

function wcPowerRankingConferencia(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): string
{
    $termo = trim($termo);
    $liga = wcNormalizarLiga($termo !== '' ? $termo : ($ligaDoGrupo ?: 'ELITE'));
    if (!$liga && $termo !== '') {
        // Mesma gentileza do /power: nome de time abre a ficha.
        [$time, $erro] = wcResolverTime($pdo, $termo, $ligaDoGrupo);
        if ($time) return wcPowerDoTime($pdo, $time);
        return $erro ?: "Não reconheci \"{$termo}\" como liga nem como time.";
    }
    if (!$liga) return "Liga não reconhecida. Use ELITE, NEXT, RISE ou ROOKIE.";

    $fichas = wcFichasDeForca($pdo, $liga);
    if (!$fichas) return "Os times da {$liga} ainda não têm quinteto montado.";

    $porConf = [];
    foreach ($fichas as $f) $porConf[$f['conferencia'] ?? 'SEM'][] = $f;

    // Leste e Oeste na ordem de sempre; o resto (se houver) depois.
    $ordem = array_values(array_unique(array_merge(
        array_intersect(['LESTE', 'OESTE'], array_keys($porConf)),
        array_keys($porConf)
    )));

    /* O subtitulo diz de que a nota e feita; com a conta mudada, dizer
       "pontuacao e campanha" seria mandar o leitor procurar peso que nao
       existe mais. @see wcNotaDePower */
    $sub = 'elenco, astros e encaixe, com um tanto de divisão e do último playoff';
    $txt = "*Power Ranking {$liga} · por conferência*\n_{$sub}_\n";
    foreach ($ordem as $conf) {
        $lista = $porConf[$conf];
        $titulo = $conf === 'SEM' ? 'Sem conferência' : ucfirst(mb_strtolower($conf, 'UTF-8'));
        $txt .= "\n*{$titulo}*\n";
        foreach ($lista as $i => $f) $txt .= wcLinhaDePower($f, $i + 1, false, false);   // sem o posto na tabela
    }
    return rtrim($txt);
}

/**
 * /atualizados — quem ainda não fez a atualização de elenco da liga.
 *
 * OS DOIS PONTOS, SEMPRE (pedido do Marcos, 16/11/2026). O time precisa das
 * ESTATÍSTICAS lançadas e das LETRAS atualizadas depois da progression; quem
 * fez um e não fez o outro está devendo igual. A trava de troca continua
 * cobrando só um dos dois conforme o momento da temporada — ela decide quem
 * pode negociar, esta lista diz quem tem trabalho pra fazer, e são perguntas
 * diferentes. A conta de cada ponto é a mesma da trava
 * (@see travaElencoDosDoisPontos), então as duas nunca discordam do número.
 *
 * CADA LINHA DIZ O QUE FALTA, e só o que falta: "stats 2/6", "letras 0/6", ou
 * os dois. Sem isso o GM lia "3 de 6" e não sabia o que ir fazer.
 *
 * MOSTRA MESMO COM A TRAVA DESLIGADA, de propósito: a pergunta "quem está
 * devendo" é útil antes de ligar a chave, que é justamente quando o admin
 * quer saber quantos seriam barrados. O cabeçalho diz em qual caso a liga está.
 */
function wcAtualizados(PDO $pdo, string $termo = '', ?string $ligaDoGrupo = null): string
{
    require_once __DIR__ . '/../backend/trava_elenco.php';

    $termo = trim($termo);
    $liga = wcNormalizarLiga($termo !== '' ? $termo : ($ligaDoGrupo ?: 'ELITE'));
    if (!$liga) return "Liga não reconhecida. Use ELITE, NEXT, RISE ou ROOKIE.";

    try {
        $cfg = travaElencoConfig($pdo, $liga);
        $times = travaElencoDosDoisPontos($pdo, $liga);
    } catch (Throwable $e) {
        error_log('[wcAtualizados] ' . $e->getMessage());
        return "Não consegui ler a atualização de elenco da {$liga} agora.";
    }
    if (!$times) return "Nenhum time com dono na {$liga}.";

    $precisa     = (int)($times[0]['precisa'] ?: 6);
    $letrasValem = !empty($times[0]['letras']['disponivel']);

    $devendo = array_values(array_filter(
        $times,
        fn($t) => empty($t['stats']['ok']) || empty($t['letras']['ok'])
    ));

    /* SEM SUBTÍTULO explicando a regra (pedido do Marcos, 10/11/2026). O que
       cada um deve agora está escrito na própria linha. */
    $txt = "📋 *Atualização de elenco — {$liga}*\n";

    /* A trava desligada muda o que a lista SIGNIFICA, não o que ela mostra:
       sem isso o grupo lê a lista como "esses estão barrados" e cobra gente
       que não está barrada de nada. */
    if (empty($cfg['ativa'])) {
        $txt .= "_A trava está desligada: ninguém está barrado de trocar por isso._\n";
    }

    /* SEM A FOTO DA PROGRESSION não dá pra saber quem mexeu nas letras, e
       calar sobre isso faria a lista parecer que só cobra metade por bug. */
    if (!$letrasValem) {
        $txt .= "_Só as estatísticas entram na conta: a progression desta temporada ainda não foi marcada._\n";
    }

    if (!$devendo) {
        return $txt . "\n✅ *Todos os " . count($times) . " em dia.*";
    }

    $txt .= "\n❌ *Faltam " . count($devendo) . " de " . count($times) . "*\n";

    // Quem deve mais aparece primeiro — é quem precisa ser cobrado.
    $falta = function (array $t) use ($precisa): int {
        $f = empty($t['stats']['ok'])  ? max(0, $precisa - (int)$t['stats']['tem'])  : 0;
        $f += empty($t['letras']['ok']) ? max(0, $precisa - (int)$t['letras']['tem']) : 0;
        return $f;
    };
    usort($devendo, fn($a, $b) => ($falta($b) <=> $falta($a)) ?: strcmp($a['nome'], $b['nome']));

    foreach ($devendo as $t) {
        $partes = [];
        if (empty($t['stats']['ok']))  $partes[] = "stats {$t['stats']['tem']}/{$precisa}";
        if (empty($t['letras']['ok'])) $partes[] = "letras {$t['letras']['tem']}/{$precisa}";
        $txt .= "• {$t['nome']} — " . implode(' + ', $partes) . "\n";
    }

    $emDia = count($times) - count($devendo);
    if ($emDia > 0) $txt .= "\n_✅ {$emDia} em dia._";
    return rtrim($txt);
}

/**
 * /divisoes — as seis divisões da ELITE, com a ordem de força dentro de cada uma.
 *
 * SÓ A ELITE TEM DIVISÃO. Veio da tela Realign League do 2K (print do Marcos,
 * 10/11/2026) e é o que decide contra quem o time joga mais vezes na
 * temporada — por isso a ordem aqui é a do power ranking, e não a da tabela:
 * a pergunta que o comando responde é "quem eu tenho pela frente o ano
 * inteiro", não "quem está ganhando agora".
 *
 * A NOTA DA DIVISÃO é a média das notas de power dos times dela, na mesma
 * escala de 0 a 100 do /power. É ela que diz se a divisão é dura ou macia —
 * duas divisões podem ter o mesmo líder e um fundo completamente diferente.
 *
 * Divisão sem time nenhum não aparece: tabela vazia não é informação.
 */
function wcDivisoes(PDO $pdo, string $termo = '', ?string $ligaDoGrupo = null): string
{
    $termo = trim($termo);
    $liga = wcNormalizarLiga($termo !== '' ? $termo : ($ligaDoGrupo ?: 'ELITE'));

    /* Pedir /divisoes em outra liga não é erro de digitação — é alguém
       querendo saber se existe. A resposta diz que não existe e por quê. */
    if ($liga && $liga !== 'ELITE') {
        return "A *{$liga}* não tem divisão — só a ELITE tem. Lá são seis: Northwest, Pacific e Southwest no Oeste; Atlantic, Central e Southeast no Leste.";
    }

    $fichas = wcFichasDeForca($pdo, 'ELITE');
    if (!$fichas) return "Os times da ELITE ainda não têm quinteto montado.";

    $porDivisao = [];
    $sem = [];
    foreach ($fichas as $f) {
        if ($f['divisao']) $porDivisao[$f['divisao']][] = $f;
        else               $sem[] = $f['curto'];
    }
    if (!$porDivisao) {
        return "Nenhum time da ELITE está com divisão definida ainda.";
    }

    /* A ordem das divisões é a da própria tabela (`importance`), que guarda a
       sequência da tela do 2K: Oeste primeiro. Ordenar por nome jogaria
       Atlantic na frente de Northwest e desmontaria as conferências. */
    uksort($porDivisao, function ($a, $b) use ($porDivisao) {
        $oa = $porDivisao[$a][0]['divisao_ordem'] ?? 0;
        $ob = $porDivisao[$b][0]['divisao_ordem'] ?? 0;
        return ($ob <=> $oa) ?: strcmp($a, $b);
    });

    $txt = "🗺️ *Divisões da ELITE*\n_a ordem dentro de cada divisão é a do power ranking_\n";

    $confAtual = null;
    foreach ($porDivisao as $nome => $lista) {
        // Todos os times de uma divisão estão na mesma conferência; o
        // cabeçalho sai da primeira ficha em vez de uma consulta a mais.
        $conf = $lista[0]['conferencia'] ?? null;
        if ($conf !== $confAtual) {
            $confAtual = $conf;
            $txt .= "\n*" . ($conf ? ucfirst(mb_strtolower($conf, 'UTF-8')) : 'Sem conferência') . "*\n";
        }

        $notas = array_map(fn($f) => (float)$f['nota'], $lista);
        /* Uma casa decimal, e nao inteiro: tres divisoes caem perto de 79 e
           arredondar fazia as tres saírem com o MESMO numero, o que no grupo
           parece erro de conta em vez de empate. */
        $mediaNota = number_format(array_sum($notas) / count($notas), 1, ",", "");
        $txt .= "\n*{$nome}* _(" . count($lista) . " times · nota {$mediaNota})_\n";
        foreach ($lista as $i => $f) $txt .= wcLinhaDePower($f, $i + 1, false, false);
    }

    if ($sem) $txt .= "\n_Sem divisão:_ " . implode(', ', $sem);
    return rtrim($txt);
}

/**
 * /opta — as chances da edição: campeão, subir e cair.
 *
 * O NOME É HOMENAGEM, E A CONTA NÃO É CHUTE. A mesma simulação que desenha o
 * SuperComputador no Mundo FBA (backend/supercomputador.php) responde aqui:
 * a edição inteira sorteado a partir dos pontos de hoje, com os elencos
 * envelhecendo pela curva de idade medida na própria FBA.
 *
 * CAMPEÃO É QUEM TERMINA O EDIÇÃO EM 1º no ranking geral — não o campeão dos
 * playoffs de uma temporada. É a corrida que a liga disputa de verdade, e é
 * o que decide quem sobe e quem cai. Vale igual nas quatro ligas; na ELITE,
 * onde não há pra onde subir, o 1º lugar é o troféu.
 *
 * Três listas, cinco times cada, porque é o que cabe numa mensagem de grupo
 * sem virar rolagem. DA ELITE NÃO SE SOBE, então lá a lista do meio não
 * aparece — fingir uma "chance de subir" pra quem já está na liga de cima
 * seria inventar uma porta sem o outro lado.
 */
function wcOpta(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): string
{
    require_once __DIR__ . '/../backend/supercomputador.php';

    $termo = trim($termo);
    $liga = wcNormalizarLiga($termo !== '' ? $termo : ($ligaDoGrupo ?: 'ELITE'));

    /* Mesma gentileza do /power: nome de time abre a ficha daquele time. É o
       uso mais natural do comando depois da lista — quem lê "7,2%" ao lado do
       próprio nome quer saber de onde veio. */
    if (!$liga && $termo !== '') {
        [$time, $erro] = wcResolverTime($pdo, $termo, $ligaDoGrupo);
        if ($time) return wcOptaDoTime($pdo, $time);
        return $erro ?: "Não reconheci \"{$termo}\" como liga nem como time.";
    }
    if (!$liga) return 'Liga não reconhecida. Use ELITE, NEXT, RISE ou ROOKIE.';

    $p = scPacoteDaLiga($pdo, $liga);
    if (empty($p['tem_dados'])) return "A {$liga} ainda não tem temporada e elenco pra projetar.";

    $t = $p['temporada'];

    $top = function (string $campo) use ($p): array {
        $xs = $p['times'];
        usort($xs, fn($a, $b) => $b[$campo] <=> $a[$campo]);
        return array_values(array_filter(array_slice($xs, 0, 5), fn($l) => (float)$l[$campo] > 0));
    };
    $lista = function (array $linhas, string $campo): string {
        $out = '';
        foreach ($linhas as $i => $l) $out .= ($i + 1) . '. *' . $l['nome'] . '* — ' . scPct((float)$l[$campo]) . "\n";
        return $out;
    };

    $txt = "🤖 *OPTA FBA · {$liga}*\n_T{$t['numero']}" . ($t['total'] ? "/{$t['total']}" : '')
         . ' · ' . ($t['restantes'] === 0 ? 'edição decidida'
                 : ($t['restantes'] === 1 ? 'falta 1 temp.' : "faltam {$t['restantes']} temp."))
         . ($t['em_disputa'] > 0 ? " · {$t['em_disputa']} pts em disputa" : '') . "_\n";

    /* TÍTULO SECO. Tinha a régua entre parênteses em cada um ("1º no
       ranking, somando até a T20"), e no grupo isso era mais texto que
       resposta — três vezes a mesma frase numa mensagem só. A régua
       continua escrita no Mundo FBA, embaixo dos mesmos números. */
    $campeao = $top('campeao');
    if ($campeao) {
        $txt .= "\n🏆 *Campeão da edição*\n" . $lista($campeao, 'campeao');
    }

    if (!empty($p['tem_subida'])) {
        $sobe = $top('cima');
        if ($sobe) $txt .= "\n🟢 *Subir*\n" . $lista($sobe, 'cima');
    }

    $cai = $top('baixo');
    $txt .= $cai
        ? "\n🔴 *Cair*\n" . $lista($cai, 'baixo')
        : "\n🔴 *Cair* — ninguém com chance medível de terminar lá embaixo.\n";

    /* SÓ AS TRÊS LISTAS. Tinha aqui uma linha de destaques e um rodapé
       explicando a conta; no grupo, os dois juntos faziam a mensagem ser
       mais explicação que resposta. A régua continua escrita no Mundo FBA,
       embaixo dos mesmos números, e os destaques continuam lá também. */

    return rtrim($txt);
}

/**
 * A FICHA DO TIME NO SUPERCOMPUTADOR — /meuopta, ou /opta <time>.
 *
 * A lista responde "quem leva"; a ficha responde "e eu?". São perguntas
 * diferentes e a segunda é a que mais volta no grupo: quem se vê em 18º numa
 * lista de cinco quer saber onde está em cada corrida, não só na que perdeu.
 *
 * Tudo sai do MESMO pacote que a lista usa (scPacoteDaLiga), então a ficha
 * nunca discorda do /opta — nem por arredondamento, porque é a mesma
 * simulação lida de outro jeito.
 */
function wcOptaDoTime(PDO $pdo, array $time): string
{
    require_once __DIR__ . '/../backend/supercomputador.php';

    $liga = strtoupper((string)($time['league'] ?? ''));
    $nome = wcNomeDoTime($time);
    $p = scPacoteDaLiga($pdo, $liga);
    if (empty($p['tem_dados'])) return "A {$liga} ainda não tem temporada e elenco pra projetar.";

    $eu = null;
    foreach ($p['times'] as $l) if ((int)$l['id'] === (int)$time['id']) { $eu = $l; break; }
    if (!$eu) return "O {$nome} não entrou na conta — o elenco está vazio no cadastro.";

    $t = $p['temporada'];
    $fim = 'T' . $t['fim'];
    $n = count($p['times']);

    /* A posição em cada corrida. Sozinha, "4,1% de 1º lugar" não diz se é
       muito ou pouco; "4,1%, o 6º da liga" diz. */
    $posto = function (string $campo) use ($p, $eu): int {
        $i = 1;
        foreach ($p['times'] as $l) {
            if ((int)$l['id'] !== (int)$eu['id'] && $l[$campo] > $eu[$campo]) $i++;
        }
        return $i;
    };
    $ordinal = fn(int $i): string => $i . 'º';
    $casas = fn(int $k): string => $k . ($k === 1 ? ' posição' : ' posições');

    $txt  = "🤖 *OPTA FBA · {$nome}*\n";
    $txt .= "_{$liga} · " . ($t['edicao'] ? "Edição {$t['edicao']} · " : '')
          . "T{$t['numero']}" . ($t['total'] ? "/{$t['total']}" : '')
          . ' · ' . ($t['restantes'] === 0 ? 'edição decidida'
                  : ($t['restantes'] === 1 ? 'falta 1 temporada' : "faltam {$t['restantes']} temporadas"))
          . ($t['em_disputa'] > 0 ? " · até {$t['em_disputa']} pts em disputa" : '') . "_\n";

    $txt .= "\n🏁 *No ranking da edição, somando até a {$fim}*\n";
    /* O posto só sai quando a chance existe: com 0% metade da liga empata no
       mesmo lugar, e "0% — 10º de 30" lê como contradição. */
    $txt .= '• Campeão (1º no ranking): *' . scPct((float)$eu['campeao']) . '*'
          . ($eu['campeao'] > 0 ? ' — ' . $ordinal($posto('campeao')) . " de {$n}" : '') . "\n";
    /* PÓDIO E SUBIDA SÃO QUASE A MESMA LINHA: top 3 contra top 4, uma posição
       de diferença, e as duas juntas saíam com números colados ("pódio <1%,
       subir 1%"). Fica a que a liga decide por ela — subir. Na ELITE, onde
       não há pra onde subir, o pódio é a régua do meio que sobra entre ser
       campeão e cair. */
    if (!empty($p['tem_subida'])) {
        $txt .= "• Subir (top {$p['zona_cima']}): " . scPct((float)$eu['cima']) . "\n";
    } else {
        $txt .= '• Terminar no pódio: ' . scPct((float)$eu['top3']) . "\n";
    }
    $txt .= "• Cair (últimos {$p['zona_baixo']}): " . scPct((float)$eu['baixo']) . "\n";

    $txt .= "\n📊 *Os pontos da edição*\n";
    $txt .= '• Hoje: ' . $ordinal((int)$eu['pos_hoje']) . " com {$eu['pts_hoje']}\n";
    $txt .= "• Projetado na {$fim}: " . $ordinal((int)$eu['pos_proj']) . " com {$eu['pts_fim']} "
          . "_(faixa {$eu['pts_lo']}–{$eu['pts_hi']})_\n";
    $txt .= '• Movimento: ' . ($eu['delta'] > 0 ? 'sobe ' . $casas((int)$eu['delta'])
                            : ($eu['delta'] < 0 ? 'cai ' . $casas(abs((int)$eu['delta']))
                                                : 'fica onde está')) . "\n";

    $txt .= "\n💪 *O elenco*\n";
    $txt .= '• Força ' . number_format((float)$eu['forca'], 1, ',', '.')
          . ' — ' . $ordinal($posto('forca')) . " de {$n}"
          . ($eu['idade'] !== null ? ' · idade ' . number_format((float)$eu['idade'], 1, ',', '.') : '') . "\n";
    /* Sem rotulo: o proprio valor ja diz do que se trata, e com ele a
       linha saia "Janela: *Janela fechando*". */
    $txt .= '• *' . $eu['janela'] . '*'
          . ($eu['pico'] > $t['numero'] ? " — auge na T{$eu['pico']}" : ' — o auge é agora')
          . ($eu['picks'] > 0 ? " · {$eu['picks']} picks de 1ª" : ' · sem pick de 1ª') . "\n";

    /* SÓ OS NÚMEROS DO TIME. Tinha aqui quem era o favorito da liga e um
       rodapé explicando a régua; a ficha é sobre o time de quem pediu, e
       quem quer o resto tem o /opta e o Mundo FBA, onde a régua está
       escrita embaixo dos mesmos números. */

    return rtrim($txt);
}

/** /meuopta — a ficha do time de quem mandou a mensagem. */
function wcMeuOpta(PDO $pdo, string $deQuem, ?string $ligaDoGrupo): string
{
    [$t, $erro] = wcTimeDeQuemPerguntou($pdo, $deQuem, $ligaDoGrupo);
    return $erro ?: wcOptaDoTime($pdo, $t);
}

/**
 * /escaleai — o escaleAi em três listas: o dia, a semana e o geral.
 *
 * ── POR QUE OS TRÊS NUMA MENSAGEM SÓ ────────────────────────────────
 *
 * São três perguntas diferentes e todas curtas: "quem ganhou ontem",
 * "quem está levando os FBA Points desta semana" e "quem manda no
 * campeonato". Três comandos separados seriam três mensagens pra
 * responder o que cabe em quinze linhas — e quem pergunta uma
 * normalmente quer as outras duas.
 *
 * O CABEÇALHO É O QUE MAIS SERVE: ele diz se tem jogo hoje e até que
 * horas dá pra escalar. O ranking é o assunto, mas o prazo é a ação.
 *
 * @see backend/fantasy_nba.php, de onde sai cada número
 */
function wcEscaleAi(PDO $pdo): string
{
    require_once __DIR__ . '/../backend/fantasy_nba.php';

    $hoje = (new DateTimeImmutable('now', new DateTimeZone(FNBA_FUSO)))->format('Y-m-d');

    /* ── O cabeçalho: tem jogo hoje? até quando dá pra escalar? ────── */
    $txt = "🏀 *escaleAi*\n";
    $rodadaHoje = fnbaRodadaDoDia($pdo, $hoje);
    if ($rodadaHoje) {
        $n = (int)$rodadaHoje['jogos'];
        $txt .= '_hoje: ' . $n . ($n === 1 ? ' jogo' : ' jogos');
        $txt .= fnbaAberta($rodadaHoje)
            ? ' · escale até ' . date('H:i', strtotime($rodadaHoje['fecha_em'])) . "_\n"
            : " · escalação fechada_\n";
    } else {
        $txt .= "_hoje a NBA não joga_\n";
    }

    $dia = static function (string $d): string {
        $sem = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];
        $x = new DateTimeImmutable($d);
        return $sem[(int)$x->format('w')] . ', ' . $x->format('d/m');
    };
    $pts = static fn($v): string => number_format((float)$v, 1, ',', '.');

    /* A lista é sempre a mesma forma; o que muda é de onde vêm as linhas. */
    $lista = static function (array $linhas) use ($pts): string {
        $out = '';
        foreach ($linhas as $i => $l) {
            $out .= ($i + 1) . '. *' . ($l['nome'] ?? 'GM') . '* — '
                  . $pts($l['total'] ?? $l['pontos'] ?? 0) . "\n";
        }
        return $out;
    };

    /* ── O dia: a última rodada JÁ APURADA ──────────────────────────
       Não a de hoje: enquanto os jogos não acabam ela não tem pontos, e
       um ranking de zeros não é resposta. */
    $ult = $pdo->query("SELECT id, dia FROM fnba_rodadas WHERE status = 'apurada'
                         ORDER BY dia DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

    $doDia    = $ult ? fnbaRanking($pdo, (int)$ult['id'], 5) : [];
    $sem      = fnbaSemanaDe($pdo, $hoje);
    $daSemana = fnbaTabelaDaSemana($pdo, $sem['inicio'], $sem['fim'], 5);
    $geral    = fnbaRankingGeral($pdo, null, null, 5);

    /* ── AS TRÊS COMEÇAM IGUAIS, E ISSO NÃO É DEFEITO ────────────────
       Na primeira rodada da semana, dia, semana e geral são a mesma
       lista — e vão sendo a mesma de novo toda segunda-feira. Três
       títulos pro mesmo top 5 é triplicar a mensagem sem dizer nada
       novo, então a repetida vira uma linha de aviso. */
    $mesma = static function (array $a, array $b): bool {
        if (!$a || count($a) !== count($b)) return false;
        foreach ($a as $i => $l) {
            if (($l['user_id'] ?? null) !== ($b[$i]['user_id'] ?? null)) return false;
            if ((float)($l['total'] ?? $l['pontos'] ?? 0)
                !== (float)($b[$i]['total'] ?? $b[$i]['pontos'] ?? 0)) return false;
        }
        return true;
    };
    $semanaRepete = $mesma($daSemana, $doDia);
    $geralRepete  = $mesma($geral, $daSemana) || $mesma($geral, $doDia);

    if ($doDia) {
        $quando = $ult['dia'] === $hoje ? 'hoje' : $dia($ult['dia']);
        $txt .= "\n🔥 *Rodada de " . $quando . "*\n" . $lista($doDia);
    }

    /* A semana é a que paga os FBA Points — por isso o intervalo no título:
       quem chega na quinta precisa saber desde quando está contando. */
    if ($daSemana && !$semanaRepete) {
        $txt .= "\n📅 *Semana (" . date('d/m', strtotime($sem['inicio']))
              . ' a ' . date('d/m', strtotime($sem['fim'])) . ")*\n" . $lista($daSemana);
    }

    if ($geral && !$geralRepete) {
        $txt .= "\n🏆 *Geral*\n" . $lista($geral);
    }

    /* Um aviso só, cobrindo o que foi omitido. */
    if ($doDia && $semanaRepete && $geralRepete) {
        $txt .= "\n_Primeira rodada da semana: semana e geral são esta mesma lista._\n";
    } elseif ($daSemana && $geralRepete && !$semanaRepete) {
        $txt .= "\n_O geral ainda é igual ao da semana._\n";
    }

    /* Nenhuma rodada apurada: as três listas vêm vazias, e aí a mensagem
       precisa dizer o que está faltando em vez de só não ter nada. */
    if (!$doDia && !$daSemana && !$geral) {
        $txt .= "\nAinda não teve rodada apurada. Os rankings aparecem depois"
              . " que os jogos do dia terminam.\n";
    }

    return rtrim($txt) . "\n\n_fbabrasil.com.br/escaleai.php_";
}
/**
 * Manda o quiz do dia passar a sair NESTE grupo.
 *
 * Existe porque o caminho pela tela tem um passo a mais que ninguém adivinha:
 * o grupo precisa estar cadastrado pra aparecer no seletor, e o identificador
 * dele é um número de 18 dígitos que não aparece em lugar nenhum do WhatsApp.
 * Digitar /quizaqui dentro do grupo certo resolve os dois de uma vez — o
 * próprio comando carrega o identificador.
 *
 * NÃO responde no grupo. É configuração, não conversa: o grupo inteiro veria
 * um recado que interessa a uma pessoa só. A confirmação vai no privado de
 * quem digitou, que é quem precisa saber se pegou.
 *
 * Só admin. Sem isso, qualquer um puxaria o quiz pro grupo dele — e o silêncio
 * no grupo vale pra recusa também: quem não podia não descobre que existe.
 *
 * Devolve sempre string vazia, que é como o webhook entende "atendido, sem
 * resposta".
 */
function wcQuizAqui(PDO $pdo, string $deQuem, string $grupoJid): string
{
    $digitos = preg_replace('/\D+/', '', explode('@', $deQuem)[0] ?? '');
    $privado = strlen($digitos) >= 8 && !str_contains($deQuem, '@lid')
             ? $digitos . '@s.whatsapp.net' : null;

    /** Responde no PV, se der pra saber quem é. */
    $avisar = function (string $txt) use ($pdo, $privado, $deQuem) {
        if ($privado) whatsappEnfileirar($pdo, $privado, $txt, false, 'comando',
                                         null, null, $deQuem, 'quizaqui');
        return '';
    };

    if ($grupoJid === '' || !str_ends_with($grupoJid, '@g.us')) {
        return $avisar("O /quizaqui só funciona dentro do grupo que vai receber o quiz.");
    }
    if (!$privado) {
        // Sem telefone não dá nem pra confirmar quem é, nem pra avisar no PV.
        return '';
    }

    // Admin pelo cadastro, casando o telefone. Mesma tolerância dos comandos
    // "meus": número inteiro primeiro, depois os últimos 8 dígitos.
    $eh = false;
    try {
        $st = $pdo->query("SELECT phone, user_type FROM users WHERE phone IS NOT NULL AND phone <> ''");
        $fim = substr($digitos, -8);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $d = preg_replace('/\D+/', '', (string)$u['phone']);
            if (($d === $digitos || (strlen($d) >= 8 && substr($d, -8) === $fim))
                && ($u['user_type'] ?? '') === 'admin') { $eh = true; break; }
        }
    } catch (Throwable $e) { /* sem cadastro legível: cai no não-admin */ }

    if (!$eh) return '';   // não é admin: silêncio total, nem no PV

    require_once dirname(__DIR__) . '/backend/quiz.php';
    quizGarantirTabelas($pdo);

    // Cadastra o grupo (é o que faz o bot atender aqui) e aponta o quiz.
    $pdo->exec("CREATE TABLE IF NOT EXISTS whatsapp_grupos_comando (
        jid VARCHAR(120) PRIMARY KEY,
        nome VARCHAR(120) NULL,
        liga ENUM('ELITE','NEXT','RISE','ROOKIE') NULL,
        ativo TINYINT(1) NOT NULL DEFAULT 1,
        criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->prepare("INSERT INTO whatsapp_grupos_comando (jid, nome, ativo) VALUES (?,?,1)
                   ON DUPLICATE KEY UPDATE ativo = 1")
        ->execute([$grupoJid, 'Grupo do quiz']);
    $pdo->prepare("UPDATE whatsapp_config SET quiz_grupo = ? WHERE id = 1")->execute([$grupoJid]);

    // Relê antes de confirmar: dizer "pronto" sem ter gravado é o pior
    // desfecho possível justo no comando que existe pra consertar isso.
    if (quizGrupoDoQuiz($pdo) !== $grupoJid) {
        return $avisar("Não consegui gravar o grupo do quiz. Tente por Gestão › Quiz.");
    }
    // Vale JÁ pro que for mandado à mão, e amanhã pro automático — as duas
    // coisas passam por quizGrupoDoQuiz(). Dizer só "a partir de amanhã"
    // faria o admin achar que precisa esperar pra testar.
    return $avisar("✅ Fechado. O quiz passa a sair no grupo onde você digitou /quizaqui.\n\n"
                 . "Vale agora pro que você mandar pela tela, e às " . BOT_QUIZ_HORA
                 . " de amanhã pro automático.");
}

/**
 * Todo GM com telefone no cadastro, com o time dele.
 *
 * Uma consulta por requisição, e não uma por número procurado: com uma menção
 * de @fulano por frase, procurar de novo a cada uma seria a mesma leitura
 * repetida. São poucas dezenas de linhas.
 */
function wcGmsComTelefone(PDO $pdo): array
{
    static $cache = null;
    if ($cache !== null) return $cache;

    return $cache = $pdo->query("
        SELECT t.id, t.name, t.city, t.mascot, t.league, t.conference,
               u.name AS gm, u.id AS user_id, u.phone
        FROM users u JOIN teams t ON t.user_id = u.id
        WHERE u.phone IS NOT NULL AND u.phone <> ''
        ORDER BY FIELD(t.league,'ELITE','NEXT','RISE','ROOKIE')
    ")->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * A REGRA DE CASAR TELEFONE, num lugar só.
 *
 * Número inteiro primeiro; só se não achar ninguém é que cai nos últimos 8
 * dígitos — a rede de segurança pra cadastro antigo, sem o 9 do celular ou sem
 * o DDI. Nessa ordem, e não direto no sufixo, porque 8 dígitos batem entre
 * países diferentes: um +1 e um +55 podem terminar igual, e aí o bot
 * responderia com o time de outra pessoa.
 *
 * A comparação é em PHP, e não em SQL: REGEXP_REPLACE só existe do MySQL 8 pra
 * cima e eu não controlo a versão da hospedagem.
 *
 * Devolve TODOS os que bateram — quem chamou é que decide o que fazer com
 * empate, e as duas chamadas decidem diferente.
 */
function wcAcharPeloTelefone(array $todos, string $digitos): array
{
    $so = fn($t) => preg_replace('/\D+/', '', (string)$t['phone']);

    $achados = array_values(array_filter($todos, fn($t) => $so($t) === $digitos));
    if ($achados) return $achados;

    if (strlen($digitos) < 8) return [];
    $fim = substr($digitos, -8);
    return array_values(array_filter($todos, function ($t) use ($so, $fim) {
        $d = $so($t);
        return strlen($d) >= 8 && substr($d, -8) === $fim;
    }));
}

/**
 * TROCA AS MENÇÕES PELO NOME DE QUEM FOI MARCADO.
 *
 * Marcar alguém no WhatsApp não manda o nome: o texto chega literalmente como
 * "@5531971356427", e o nome de exibição vai num campo à parte que a Evolution
 * nem sempre repassa. Pro modelo aquilo é uma sequência de dígitos.
 *
 * Medido antes disto existir: "/duvida chama o @5531971356427 de burro" gravou
 * na memória o assunto "@5531971356427". Ninguém nunca ia perguntar por esse
 * assunto de novo — a lembrança nascia morta.
 *
 * Aqui o número vira "Bruno Coelho (Oakland Blue Foxes)" antes de a pergunta
 * chegar no modelo. É a MESMA busca por telefone que identifica quem mandou a
 * mensagem, e é de propósito: um número que o bot reconhece num sentido tem
 * que ser reconhecido no outro.
 *
 * Número que não está em cadastro nenhum fica como está. Trocar por "alguém"
 * ou apagar seria pior: o modelo perderia a informação de que ali havia uma
 * pessoa, e a pergunta viraria outra.
 */
function wcTrocarMencoes(PDO $pdo, string $texto, ?array &$citados = null): string
{
    $citados = [];
    if (!str_contains($texto, '@')) return $texto;

    $novo = preg_replace_callback('/@(\d{8,15})\b/', function ($m) use ($pdo, &$citados) {
        $achados = wcAcharPeloTelefone(wcGmsComTelefone($pdo), $m[1]);

        // Empate no sufixo de 8 dígitos: não adivinha. Dois GMs possíveis e um
        // chute erra metade das vezes — e o erro aqui é pôr o apelido na
        // pessoa errada, na frente do grupo.
        if (count($achados) !== 1) return $m[0];

        $t = $achados[0];
        $legivel = trim((string)$t['gm']) . ' (' . wcNomeDoTime($t) . ')';

        /* O texto fica LEGÍVEL e o id vai por fora.
           Pôr "teams.id 123" dentro da frase resolveria a consulta e estragaria
           a resposta: o modelo repete o trecho como está — na primeira versão
           ele devolveu "o Bruno Coelho (Oakland Blue Foxes) é o fominha", com
           os parênteses e tudo. Com o id ali dentro, sairia isso mais um número
           de tabela no grupo. */
        $citados[] = [
            'nome'    => trim((string)$t['gm']),
            'time'    => wcNomeDoTime($t),
            'liga'    => (string)$t['league'],
            'team_id' => (int)$t['id'],
        ];
        return $legivel;
    }, $texto);

    return $novo ?? $texto;
}

/**
 * Acha o time de quem mandou a mensagem, pelo número do WhatsApp.
 *
 * Voltou depois de os telefones serem padronizados: antes metade dos cadastros
 * estava sem o 55, e um comando que erra a pessoa é pior que comando nenhum.
 *
 * A regra de casar o número mora em wcAcharPeloTelefone(). Se sobrar mais de
 * um, não adivinha.
 * Retorna [time|null, mensagemDeErro|null].
 */
function wcTimeDeQuemPerguntou(PDO $pdo, string $deQuem, ?string $ligaDoGrupo): array
{
    // Vem como 5511999999999@s.whatsapp.net; interessa só o número.
    $digitos = preg_replace('/\D+/', '', explode('@', $deQuem)[0] ?? '');
    if (strlen($digitos) < 8) {
        return [null, 'Não consegui identificar seu número por aqui. Use o comando com o nome do time, tipo /cap lakers.'];
    }

    // LID é o identificador interno que o WhatsApp manda no lugar do telefone
    // em alguns grupos. Os dígitos existem, mas não são número de ninguém —
    // procurar no cadastro daria "não achei", e o GM iria conferir um telefone
    // que está certo. Melhor dizer que o problema não é dele.
    if (str_contains($deQuem, '@lid')) {
        return [null, "O WhatsApp não está me passando seu número neste grupo (manda um id interno no lugar), "
                    . "então não tenho como saber qual é o seu time. Use o comando com o nome, tipo /cap lakers."];
    }

    $times = wcAcharPeloTelefone(wcGmsComTelefone($pdo), $digitos);

    if (!$times) {
        // Os últimos 4 dígitos vão junto de propósito: sem eles, "confere seu
        // número" manda o GM olhar um cadastro que pode estar certo, sem saber
        // que o WhatsApp mandou outro número. Com eles, ele compara na hora.
        return [null, "Não achei seu cadastro pelo telefone (o WhatsApp me mandou um número terminado em "
                    . substr($digitos, -4) . "). Confere se ESSE número está no seu perfil no site — "
                    . "ou use o comando com o nome do time."];
    }

    // Um GM pode ter time em mais de uma liga. No Chat Off de uma liga, é o
    // dela que interessa.
    if (count($times) > 1 && $ligaDoGrupo) {
        foreach ($times as $t) if ($t['league'] === $ligaDoGrupo) return [$t, null];
    }
    if (count($times) > 1) {
        $lista = implode(', ', array_map(fn($t) => $t['league'], $times));
        return [null, "Você tem time em mais de uma liga ({$lista}). Use o comando com o nome do time."];
    }
    return [$times[0], null];
}

/**
 * QUEM PERGUNTOU, pelo telefone — a pessoa, e não o time dela.
 *
 * O wcTimeDeQuemPerguntou casa telefone com TIME, e é o certo pros comandos
 * de basquete: não existe /meucap sem elenco. O Clube não é da liga de
 * basquete — ele é da casa — e alguém pode marcar série sem nunca ter tido
 * time. Exigir elenco ali seria inventar uma regra que o Clube não tem.
 *
 * O resto é igual, de propósito: mesmo recorte de dígitos, mesma recusa no
 * @lid, mesma função de casar (wcAcharPeloTelefone), pra a pessoa não receber
 * duas explicações diferentes pro mesmo telefone.
 *
 * @return array{0: ?array, 1: ?string} o usuário, ou o motivo de não achar
 */
function wcUsuarioDeQuemPerguntou(PDO $pdo, string $deQuem): array
{
    $digitos = preg_replace('/\D+/', '', explode('@', $deQuem)[0] ?? '');
    if (strlen($digitos) < 8) {
        return [null, 'Não consegui identificar seu número por aqui.'];
    }
    if (str_contains($deQuem, '@lid')) {
        return [null, "O WhatsApp não está me passando seu número neste grupo "
                    . "(manda um id interno no lugar), então não sei quem é você."];
    }

    $todos = $pdo->query("SELECT id, name, phone FROM users
                           WHERE phone IS NOT NULL AND phone <> ''")->fetchAll(PDO::FETCH_ASSOC);
    $achados = wcAcharPeloTelefone($todos, $digitos);

    if (!$achados) {
        return [null, "Não achei seu cadastro pelo telefone (o WhatsApp me mandou um número "
                    . "terminado em " . substr($digitos, -4) . "). Confere se ESSE número está "
                    . "no seu perfil no site."];
    }
    return [$achados[0], null];
}

/**
 * Quem o time colocou no trade block.
 *
 * A lista é a mesma que o GM marcou em "Meu Elenco" (players.available_for_trade)
 * — não é sugestão do bot nem quem "parece" negociável. Ordem por OVR: quem
 * pergunta o trade block quer saber o melhor que tem lá, não a ordem alfabética.
 */
function wcTradeBlock(PDO $pdo, array $time): string
{
    $ovr = wcColunaOvr($pdo);
    $st = $pdo->prepare("SELECT name, position, secondary_position, {$ovr} AS ovr, age
                         FROM players
                         WHERE team_id = ? AND available_for_trade = 1
                         ORDER BY {$ovr} DESC, name ASC");
    $st->execute([(int)$time['id']]);
    $jogadores = $st->fetchAll(PDO::FETCH_ASSOC);

    $nome = wcNomeDoTime($time);
    if (!$jogadores) {
        return "*Trade Block — {$nome}*\n\nNinguém no trade block.";
    }

    $txt = "*Trade Block — {$nome}*\n_" . count($jogadores) . ' jogador'
         . (count($jogadores) === 1 ? '' : 'es') . "_\n\n";
    foreach ($jogadores as $p) {
        // Secundária só quando é OUTRA posição: o banco às vezes repete a
        // principal ali, e saía "C/C".
        $sec = trim((string)($p['secondary_position'] ?? ''));
        $pos = $p['position'] . ($sec !== '' && $sec !== $p['position'] ? '/' . $sec : '');
        $txt .= "{$pos}: {$p['name']} {$p['ovr']} | {$p['age']}y\n";
    }
    return rtrim($txt);
}

/** O trade block do time de quem perguntou, pelo telefone. */
function wcMeuTradeBlock(PDO $pdo, string $deQuem, ?string $ligaDoGrupo): string
{
    [$t, $erro] = wcTimeDeQuemPerguntou($pdo, $deQuem, $ligaDoGrupo);
    return $erro ?: wcTradeBlock($pdo, $t);
}

/**
 * O TRADE BLOCK DA LIGA NUMA POSIÇÃO — "/tblock PG".
 *
 * A pergunta de quem procura reforço não é "o que o Lakers tem?", é "quem tem
 * armador disponível?". Sem isto só dava pra responder abrindo time por time.
 *
 * Conta a SECUNDÁRIA junto: um SF/PG está disponível pra quem procura armador,
 * e deixá-lo de fora esconderia metade do mercado. Quem entra pela secundária
 * aparece como "SF/PG", então dá pra ver que não é a posição principal dele.
 *
 * Fica na liga de quem perguntou: trade block é mercado, e mercado de outra
 * liga não serve pra fechar troca nenhuma.
 *
 * E só de WC_TBLOCK_OVR_MIN pra cima. A liga inteira numa posição passa de
 * quarenta nomes, e a lista vira uma parede no grupo — quem procura reforço
 * não está atrás do décimo armador disponível.
 */
const WC_TBLOCK_OVR_MIN = 78;

function wcTradeBlockPorPosicao(PDO $pdo, string $posicao, string $liga): string
{
    $pos = strtoupper(trim($posicao));
    $ovr = wcColunaOvr($pdo);

    /* SÓ A ALCUNHA DO TIME, sem a cidade: dentro de uma liga ela identifica o
       time sozinha, e "Los Angeles Celestials" numa lista de dezenove nomes só
       empurra a linha pra segunda fila no celular. Sai da coluna `name`, e não
       de cortar o nome completo por palavra — "San Diego Empire" viraria
       "Diego Empire". COALESCE cobre o time sem alcunha cadastrada. */
    $st = $pdo->prepare("SELECT p.name, p.position, p.secondary_position, {$ovr} AS ovr, p.age,
                                COALESCE(NULLIF(TRIM(t.name),''),
                                         TRIM(CONCAT(COALESCE(t.city,''),' ',t.name))) AS time
                           FROM players p
                           JOIN teams t ON t.id = p.team_id
                          WHERE t.league = ?
                            AND p.available_for_trade = 1
                            AND {$ovr} >= " . WC_TBLOCK_OVR_MIN . "
                            AND (UPPER(TRIM(p.position)) = ? OR UPPER(TRIM(COALESCE(p.secondary_position,''))) = ?)
                       ORDER BY {$ovr} DESC, p.name ASC");
    $st->execute([$liga, $pos, $pos]);
    $jogadores = $st->fetchAll(PDO::FETCH_ASSOC);

    if (!$jogadores) {
        return "*Trade Block {$liga} — {$pos}*\n\nNinguém de "
             . WC_TBLOCK_OVR_MIN . "+ nessa posição no trade block agora.";
    }

    $txt = "*Trade Block {$liga} — {$pos}*\n_" . count($jogadores) . ' jogador'
         . (count($jogadores) === 1 ? '' : 'es') . ' de ' . WC_TBLOCK_OVR_MIN . "+_\n\n";
    /* UMA LINHA EM BRANCO ENTRE OS JOGADORES. São dezenove nomes seguidos, e
       no WhatsApp o bloco colado vira parede — com o respiro dá pra correr o
       olho e parar em quem interessa. O nome em negrito é a âncora dessa
       leitura: é por ele que se procura, não pela posição. */
    $linhas = [];
    foreach ($jogadores as $p) {
        $sec  = trim((string)($p['secondary_position'] ?? ''));
        $dupla = $p['position'] . ($sec !== '' && $sec !== $p['position'] ? '/' . $sec : '');
        $linhas[] = "{$dupla}: *{$p['name']}* {$p['ovr']} | {$p['age']}y — _{$p['time']}_";
    }
    return rtrim($txt . implode("\n\n", $linhas));
}

/**
 * O trade block de um time pelo nome — ou de uma POSIÇÃO na liga inteira.
 *
 * "PG", "SG", "SF", "PF" e "C" nunca são nome de time, então o argumento
 * decide sozinho qual das duas perguntas foi feita e ninguém precisa decorar
 * um segundo comando.
 */
function wcTradeBlockDeTime(PDO $pdo, string $termo, ?string $ligaDoGrupo, string $deQuem = ''): string
{
    $termo = trim($termo);
    if ($termo === '') return 'Use assim: */tblock lakers* pra um time, ou */tblock PG* pra uma posição.';

    if (in_array(strtoupper($termo), ['PG', 'SG', 'SF', 'PF', 'C'], true)) {
        /* A liga sai do grupo; no privado, do time de quem perguntou. Sem liga
           não dá pra responder: o trade block da ELITE não ajuda quem joga na
           RISE, e juntar as quatro daria uma lista que ninguém pode usar. */
        $liga = strtoupper(trim((string)($ligaDoGrupo ?? '')));
        if ($liga === '' && $deQuem !== '') {
            [$t, $erroTime] = wcTimeDeQuemPerguntou($pdo, $deQuem, null);
            if (!$erroTime && $t) $liga = strtoupper(trim((string)$t['league']));
        }
        if ($liga === '') {
            return 'Não descobri sua liga. Pergunte no grupo dela, ou use */tblock ELITE PG*.';
        }
        return wcTradeBlockPorPosicao($pdo, $termo, $liga);
    }

    /* "ELITE PG" e afins: a liga na frente da posição, pra quem pergunta no
       privado ou quer a de outra liga. */
    $partes = preg_split('/\s+/', strtoupper($termo));
    if (count($partes) === 2
        && in_array($partes[0], ['ELITE', 'NEXT', 'RISE', 'ROOKIE'], true)
        && in_array($partes[1], ['PG', 'SG', 'SF', 'PF', 'C'], true)) {
        return wcTradeBlockPorPosicao($pdo, $partes[1], $partes[0]);
    }

    [$t, $erro] = wcResolverTime($pdo, $termo, $ligaDoGrupo);
    return $erro ?: wcTradeBlock($pdo, $t);
}

function wcMeuElenco(PDO $pdo, string $deQuem, ?string $ligaDoGrupo): string
{
    [$t, $erro] = wcTimeDeQuemPerguntou($pdo, $deQuem, $ligaDoGrupo);
    return $erro ?: wcTime($pdo, '', $t);
}

function wcMeuCap(PDO $pdo, string $deQuem, ?string $ligaDoGrupo): string
{
    [$t, $erro] = wcTimeDeQuemPerguntou($pdo, $deQuem, $ligaDoGrupo);
    return $erro ?: wcCap($pdo, '', $t);
}

function wcMinhasPicks(PDO $pdo, string $deQuem, ?string $ligaDoGrupo): string
{
    [$t, $erro] = wcTimeDeQuemPerguntou($pdo, $deQuem, $ligaDoGrupo);
    return $erro ?: wcPicks($pdo, '', $t);
}

/**
 * As três últimas trocas do time de quem perguntou.
 *
 * Diferente do /trocas em duas coisas: filtra pelo time (dos dois lados, que
 * quem propôs e quem recebeu trocaram igual) e conta do ponto de vista de
 * quem pergunta — "saiu" e "chegou", não "→" e "←". Na lista geral o leitor é
 * plateia; aqui ele é uma das partes, e ler a própria troca invertida é o tipo
 * de detalhe que faz duvidar do bot.
 */
function wcMinhasTrades(PDO $pdo, string $deQuem, ?string $ligaDoGrupo): string
{
    [$meu, $erro] = wcTimeDeQuemPerguntou($pdo, $deQuem, $ligaDoGrupo);
    if ($erro) return $erro;

    $st = $pdo->prepare("
        SELECT t.id, t.from_team_id, t.updated_at,
               de.city AS de_city, de.name AS de_name,
               pra.city AS pra_city, pra.name AS pra_name
        FROM trades t
        JOIN teams de  ON de.id  = t.from_team_id
        JOIN teams pra ON pra.id = t.to_team_id
        WHERE t.status = 'accepted' AND (t.from_team_id = ? OR t.to_team_id = ?)
        ORDER BY t.updated_at DESC, t.id DESC
        LIMIT 3
    ");
    $st->execute([(int)$meu['id'], (int)$meu['id']]);
    $trocas = $st->fetchAll(PDO::FETCH_ASSOC);

    $euSou = wcNomeDoTime($meu);
    if (!$trocas) return "*{$euSou}* ainda não fez nenhuma troca.";

    $txt = "*Suas últimas trocas* — {$euSou}\n";
    foreach ($trocas as $t) {
        [$doDe, $doPara] = wcItensDaTroca($pdo, (int)$t['id'], (string)($meu['league'] ?? ''));

        // Quem propôs entrega os itens marcados com from_team; quem recebeu,
        // os outros. Sem essa inversão, metade das trocas sairia trocada.
        $euPropus = (int)$t['from_team_id'] === (int)$meu['id'];
        $saiu   = $euPropus ? $doDe   : $doPara;
        $chegou = $euPropus ? $doPara : $doDe;

        $outro = $euPropus
            ? wcNomeDoTime(['city' => $t['pra_city'], 'name' => $t['pra_name']])
            : wcNomeDoTime(['city' => $t['de_city'],  'name' => $t['de_name']]);

        $quando = $t['updated_at'] ? date('d/m/Y', strtotime((string)$t['updated_at'])) : '';

        $txt .= "\n*com {$outro}*" . ($quando ? " _{$quando}_" : '') . "\n"
              . 'saiu: '   . ($saiu   ? implode(', ', $saiu)   : 'nada') . "\n"
              . 'chegou: ' . ($chegou ? implode(', ', $chegou) : 'nada') . "\n";
    }
    return rtrim($txt);
}

/**
 * O que cada lado entregou numa troca, já formatado.
 *
 * Devolve [do time "de", do time "para"]. Os itens guardam nome e OVR copiados
 * na hora da troca, então continuam certos mesmo depois de o jogador rodar por
 * mais times.
 *
 * Separado porque o /trocas e o /minhastrades leem a mesma tabela e precisam
 * do mesmo rótulo; duas cópias divergiriam no primeiro ajuste de formato.
 */
function wcItensDaTroca(PDO $pdo, int $tradeId, ?string $league = null): array
{
    // JOIN com picks pra dizer QUAL pick foi — "uma pick" não deixava ninguém
    // avaliar a troca. O ano e a rodada estão lá; era só ir buscar.
    static $st = null;
    if ($st === null) {
        $st = $pdo->prepare("SELECT ti.from_team, ti.player_name, ti.player_ovr, ti.player_age, ti.pick_id,
                                    pk.round, pk.season_year
                             FROM trade_items ti
                             LEFT JOIN picks pk ON pk.id = ti.pick_id
                             WHERE ti.trade_id = ? ORDER BY ti.id");
    }
    $st->execute([$tradeId]);

    $comSalario = strtoupper(trim((string)$league)) === 'ELITE'
               && wcLigaEmSalario($pdo, (string)$league);

    // Só o peso da pick aparece aqui. Salário de jogador, não: trade_items é
    // uma foto do dia da troca (guarda nome e OVR), e escrever o salário de
    // hoje ao lado de uma troca de duas temporadas atrás seria inventar.
    $doDe = []; $doPara = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $i) {
        if ($i['player_name']) {
            // Mesmo formato de rotuloJogadorTradeWhats() (o aviso do grupo):
            // "(OVR/IDADEy)". OVR sem idade não diz muita coisa numa troca —
            // 70 aos 21 e 70 aos 33 são negócios opostos.
            $ficha = $i['player_ovr'] ? $i['player_ovr'] . ($i['player_age'] ? '/' . $i['player_age'] . 'y' : '') : '';
            $rot = $i['player_name'] . ($ficha !== '' ? " ({$ficha})" : '');
        } elseif ($i['pick_id']) {
            $rot = $i['round']
                ? trim(($i['season_year'] ? $i['season_year'] . ' ' : '') . $i['round'] . 'ª')
                    . ($comSalario ? ' (' . capValorDaPickNaTroca((int)$i['round']) . 'M)' : '')
                : 'uma pick';
        } else {
            $rot = '?';
        }
        if (!empty($i['from_team'])) $doDe[] = $rot; else $doPara[] = $rot;
    }
    return [$doDe, $doPara];
}

/**
 * AS ESCOLHAS DO DRAFT QUE ESTÁ ACONTECENDO AGORA, de uma liga.
 *
 * "R1 2021 (Kubanacans)" no /trocas é verdade e não ajuda: quem lê quer saber
 * QUAL escolha é aquela, e a resposta — a quinta — está a duas telas de
 * distância. Enquanto o draft está rolando ela é a informação da troca; depois
 * que ele acaba, o rótulo antigo volta a ser o certo.
 *
 * A CHAVE É (RODADA, TIME DE ORIGEM), e não o dono de agora: a pick pode ter
 * sido trocada de novo depois desta troca, e aí o dono não diz mais nada. A
 * origem não muda nunca, e dentro de um draft ela é única por rodada
 * (conferido: zero duplicatas na sessão aberta).
 *
 * O ANO SAI DE draftAnoDasPicks — a mesma função que a loteria e a troca de
 * picks usam. Sem ele, a R1 do Kubanacans de 2022, 2023 e 2024 casaria com a
 * mesma linha do draft_order e toda pick futura daquele time viraria
 * "escolha 5".
 *
 * @return array{ano:int, mapa:array<string,int>} mapa["rodada:origem"] => posição
 */
function wcEscolhasDoDraftAtual(PDO $pdo, ?string $liga): array
{
    static $cache = [];
    $vazio = ['ano' => 0, 'mapa' => []];

    $liga = strtoupper(trim((string)$liga));
    if ($liga === '') return $vazio;
    if (isset($cache[$liga])) return $cache[$liga];

    try {
        $st = $pdo->prepare("SELECT ds.id, ds.season_id
                               FROM draft_sessions ds
                               JOIN seasons s ON s.id = ds.season_id
                              WHERE s.league = ? AND ds.status = 'in_progress'
                           ORDER BY ds.id DESC LIMIT 1");
        $st->execute([$liga]);
        $sessao = $st->fetch(PDO::FETCH_ASSOC);
        if (!$sessao) return $cache[$liga] = $vazio;

        $ano = draftAnoDasPicks($pdo, (int)$sessao['season_id']);
        if ($ano <= 0) return $cache[$liga] = $vazio;

        $st = $pdo->prepare("SELECT round, pick_position, original_team_id
                               FROM draft_order WHERE draft_session_id = ?");
        $st->execute([(int)$sessao['id']]);

        $mapa = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $mapa[(int)$o['round'] . ':' . (int)$o['original_team_id']] = (int)$o['pick_position'];
        }
        return $cache[$liga] = ['ano' => $ano, 'mapa' => $mapa];
    } catch (Throwable $e) {
        // Sem o número, a troca ainda aparece com o rótulo de sempre.
        error_log('wcEscolhasDoDraftAtual: ' . $e->getMessage());
        return $cache[$liga] = $vazio;
    }
}

/**
 * O número da escolha, ou null quando a pick não é do draft que está rolando.
 *
 * O rótulo leva a rodada junto ("Escolha 5 · R2") porque a posição recomeça
 * do 1 na segunda rodada — "escolha 5" sozinho seria duas picks diferentes.
 */
function wcRotuloDaEscolha(PDO $pdo, ?string $liga, $round, $seasonYear, $origemId): ?string
{
    $d = wcEscolhasDoDraftAtual($pdo, $liga);
    if ($d['ano'] <= 0 || (int)$seasonYear !== $d['ano']) return null;

    $n = $d['mapa'][(int)$round . ':' . (int)$origemId] ?? null;
    return $n === null ? null : 'Escolha ' . $n . ' · R' . (int)$round;
}

/**
 * Itens de uma troca 1x1 no formato do /trocas: um por linha, jogador com
 * "(OVR/IDADEy POS)" e pick como "R1 2030 (Time)" — o time de origem só
 * quando a pick não é de quem está mandando.
 *
 * @return array{0:string[],1:string[]} [o que o "de" envia, o que o "para" envia]
 */
function wcLinhasDaTroca(PDO $pdo, int $tradeId, int $deId, int $paraId, ?string $liga = null): array
{
    static $st = null;
    if ($st === null) {
        $st = $pdo->prepare("SELECT ti.from_team, ti.player_name, ti.player_ovr, ti.player_age, ti.player_position, ti.pick_id,
                                    pk.round, pk.season_year, pk.original_team_id, o.name AS origem
                               FROM trade_items ti
                          LEFT JOIN picks pk ON pk.id = ti.pick_id
                          LEFT JOIN teams o ON o.id = pk.original_team_id
                              WHERE ti.trade_id = ? ORDER BY ti.id");
    }
    $st->execute([$tradeId]);
    $doDe = []; $doPara = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $i) {
        $manda = !empty($i['from_team']) ? $deId : $paraId;
        if ($i['player_name']) {
            $ficha = trim(($i['player_ovr'] ? $i['player_ovr'] . ($i['player_age'] ? '/' . $i['player_age'] . 'y' : '') : '')
                   . ' ' . (string)($i['player_position'] ?? ''));
            $rot = $i['player_name'] . ($ficha !== '' ? " ({$ficha})" : '');
        } elseif ($i['pick_id']) {
            /* SE A PICK É DO DRAFT DE AGORA, o número dela é a notícia.
               @see wcRotuloDaEscolha */
            $rot = wcRotuloDaEscolha($pdo, $liga, $i['round'], $i['season_year'], $i['original_team_id'])
                ?? ($i['round'] ? 'R' . $i['round'] . ($i['season_year'] ? ' ' . $i['season_year'] : '') : 'uma pick');
            if ($i['original_team_id'] && (int)$i['original_team_id'] !== $manda && $i['origem']) {
                $rot .= " ({$i['origem']})";
            }
        } else {
            $rot = '?';
        }
        if (!empty($i['from_team'])) $doDe[] = $rot; else $doPara[] = $rot;
    }
    return [$doDe, $doPara];
}

/**
 * Os itens de uma troca de VÁRIOS times, agrupados por quem recebe.
 *
 * Irmã de wcItensDaTroca() — aquela é 1x1 e usa `trade_items`/`from_team`
 * (booleano); esta é N-vias e usa `multi_trade_items`/`to_team_id` (cada
 * item já sabe pra que time vai, não tem lado "de"). A coluna que liga o
 * item à troca é `trade_id` — não existe `multi_trade_id` na tabela.
 */
function wcItensMultiPorTime(PDO $pdo, int $multiTradeId, ?string $liga = null): array
{
    $ovr = wcColunaOvr($pdo);
    static $st = null;
    if ($st === null) {
        $st = $pdo->prepare("
            SELECT mi.to_team_id,
                   COALESCE(p.name, mi.player_name) AS nome,
                   COALESCE(p.{$ovr}, mi.player_ovr) AS ovr,
                   mi.player_age,
                   pk.season_year, pk.round, pk.original_team_id,
                   dt.city AS dc, dt.name AS dn
            FROM multi_trade_items mi
            LEFT JOIN players p ON p.id = mi.player_id
            LEFT JOIN picks pk ON pk.id = mi.pick_id
            LEFT JOIN teams dt ON dt.id = mi.to_team_id
            WHERE mi.trade_id = ?
            ORDER BY mi.id
        ");
    }
    $st->execute([$multiTradeId]);

    $porTime = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $i) {
        $destino = wcNomeDoTime(['city' => $i['dc'] ?? null, 'name' => $i['dn'] ?? null]) ?: 'Time';
        if (!empty($i['nome'])) {
            $ficha = $i['ovr'] ? $i['ovr'] . ($i['player_age'] ? '/' . $i['player_age'] . 'y' : '') : '';
            $porTime[$destino][] = $i['nome'] . ($ficha !== '' ? " ({$ficha})" : '');
        } elseif (!empty($i['pick_id']) || !empty($i['season_year'])) {
            // Mesma regra da troca 1x1 — @see wcRotuloDaEscolha.
            $porTime[$destino][] = wcRotuloDaEscolha($pdo, $liga, $i['round'], $i['season_year'], $i['original_team_id'])
                ?? trim(($i['season_year'] ? $i['season_year'] . ' ' : '') . ($i['round'] ? $i['round'] . 'ª' : 'pick'));
        }
    }
    return $porTime;
}

/**
 * Quantas trocas o /trocas mostra.
 *
 * Três, e não cinco: no WhatsApp cada troca ocupa três ou quatro linhas —
 * com cinco, a mensagem passava de vinte linhas e o grupo tinha que rolar
 * pra ver o resto do que estava conversando.
 */
const WC_TROCAS_QUANTAS = 3;

/**
 * A liga de quem mandou o comando da escala.
 *
 * O grupo das lives é UM só e a chamada é por liga, então o comando
 * precisa dizer de qual. Sem argumento vale a liga do próprio GM — que é
 * o caso de quase todo mundo. Com argumento (/comentarista RISE) dá pra
 * ajudar noutra liga, que é o motivo de o campo existir.
 */
function wcEscalaLiga(PDO $pdo, string $arg, string $deQuem, ?string $ligaDoGrupo): array
{
    // Reaproveita o resolvedor dos comandos "meus", que já trata o que eu ia
    // tratar pior: número gravado em formato diferente do cadastro,
    // casamento pelos últimos dígitos, e o @lid — o id interno que o
    // WhatsApp manda no lugar do telefone em alguns grupos, e que faria a
    // busca dizer "não achei" para quem tem o cadastro certo.
    [$time, $erro] = wcTimeDeQuemPerguntou($pdo, $deQuem, $ligaDoGrupo);
    if ($erro) return [null, null, null, $erro];

    require_once __DIR__ . '/../backend/escala_live.php';

    // O argumento virou "liga [fase]": /narrador next offs. A ordem não
    // importa — quem escreve "/narrador offs next" quis a mesma coisa, e
    // recusar por causa da ordem seria implicância.
    $partes = preg_split('/\s+/', trim($arg), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $liga = $fase = null;
    $sobrou = [];
    foreach ($partes as $p) {
        if (!$fase && ($f = escalaFaseNormalizar($p))) { $fase = $f; continue; }
        if (!$liga && ($l = wcNormalizarLiga($p)))     { $liga = $l; continue; }
        $sobrou[] = $p;
    }
    if ($sobrou) {
        return [null, null, null, 'Não entendi "' . implode(' ', $sobrou)
            . '". Use assim: */narrador next* ou */narrador next offs*.'];
    }

    // Sem liga vale a do TIME de quem mandou, que é o caso de quase todo
    // mundo. Com o nome dá pra ajudar noutra liga.
    if (!$liga) $liga = strtoupper((string)($time['league'] ?? ''));
    if (!in_array($liga, CALENDARIO_LIGAS, true)) $liga = 'ELITE';

    return [(int)$time['user_id'], $liga, $fase ?: 'todas', null];
}

/** /comentarista, /narrador, /operacional, /transmissao — soma a função. */
function wcEscalaTopar(PDO $pdo, string $funcao, string $arg, string $deQuem, ?string $ligaDoGrupo): string
{
    require_once __DIR__ . '/../backend/escala_live.php';
    [$uid, $liga, $fase, $erro] = wcEscalaLiga($pdo, $arg, $deQuem, $ligaDoGrupo);
    if ($erro) return $erro;

    $r = escalaAdicionar($pdo, $uid, $liga, $funcao, null, $fase);
    if (!$r['ok']) return (string)$r['erro'];

    // UMA LINHA, e não a confirmação de três que existia antes.
    //
    // Chegou a ficar em silêncio: vinte pessoas se oferecendo viravam vinte
    // mensagens do bot enterrando a conversa. Mas sem resposta nenhuma
    // ninguém sabe se entrou, e a pessoa reenvia o comando — o que enche o
    // grupo do mesmo jeito, só que com mensagem da pessoa.
    //
    // Então confirma, curto. A fase entra porque é o que a pessoa mais tem
    // motivo pra duvidar que pegou; as outras funções dela, não — pra isso
    // existe o /verescala, e repetir a lista inteira a cada comando é
    // justamente o que fazia a mensagem crescer.
    $rot  = escalaFuncoes()[$funcao]['rotulo'];
    $ff   = escalaFaseRotulo($fase);
    $comp = $ff ? ' _(' . $ff . ')_' : '';

    return ($r['novo'] || $r['mudou'] ? '✅' : '👍')
         . " *{$rot}* · {$liga}{$comp}";
}

/** /sair — tira da chamada da semana. */
function wcEscalaSair(PDO $pdo, string $arg, string $deQuem, ?string $ligaDoGrupo): string
{
    require_once __DIR__ . '/../backend/escala_live.php';
    // O /sair aceita os MESMOS argumentos de entrar: liga e fase. Quem topa
    // a regular e o offs e só quer largar um dos dois não tinha como dizer
    // isso — o /sair tirava dos dois.
    [$uid, $liga, $fase, $erro] = wcEscalaLiga($pdo, $arg, $deQuem, $ligaDoGrupo);
    if ($erro) return $erro;

    $r = escalaSair($pdo, $uid, $liga, null, $fase);
    if (!$r['ok']) return 'Não deu pra tirar agora. Tenta de novo.';
    if (!$r['tirou'] && !$r['vagas']) {
        $qual = $fase !== 'todas' ? ' ' . escalaFaseNaFrase($fase) : '';
        return "Você já não estava na chamada da *{$liga}*{$qual} esta semana.";
    }

    $DIAS = ['dom','seg','ter','qua','qui','sex','sáb'];
    $quando = fn($d) => $DIAS[(int)date('w', strtotime($d))] . ' ' . date('d/m', strtotime($d));
    $rot = fn($f) => escalaFuncoes()[$f]['rotulo'] ?? $f;

    // A mensagem diz o que SOBROU, e não só o que saiu. Quem manda
    // "/sair elite offs" precisa ver na resposta que continua valendo pra
    // regular — senão fica na dúvida se tirou demais e manda o comando de
    // entrar de novo, por garantia.
    if ($fase === 'todas') {
        $txt = "Pronto, tirei você da chamada da *{$liga}* desta semana.";
    } else {
        $txt = "Pronto — na *{$liga}* você não entra mais " . escalaFaseNaFrase($fase) . '.';
        if ($r['restou']) {
            $sobrou = escalaFaseNaFrase($fase === 'regular' ? 'playoffs' : 'regular');
            $txt .= "\n_Continua valendo {$sobrou}: "
                  . implode(', ', array_map($rot, $r['restou'])) . '._';
        }
    }

    // Quem entrou no lugar aparece NOMEADO: sem isso a pessoa que saiu não
    // sabe se deixou buraco, e quem ficou não sabe que a vaga foi coberta.
    if ($r['substituidos']) {
        $txt .= "\n\n🔁 *Chamei da fila:*";
        foreach ($r['substituidos'] as $s) {
            $txt .= "\n• " . $quando($s['data']) . ' — ' . $rot($s['funcao']) . ': *' . $s['nome'] . '*';
        }
    }
    if ($r['orfas']) {
        $txt .= "\n\n⚠️ *Sem ninguém na fila pra:*";
        foreach ($r['orfas'] as $o) {
            $txt .= "\n• " . $quando($o['data']) . ' — ' . $rot($o['funcao']);
        }
        $txt .= "\nQuem puder cobrir, manda o comando da função.";
    }
    return $txt;
}

/** /verescala — como está a semana. */
function wcEscalaVer(PDO $pdo, string $arg, string $deQuem, ?string $ligaDoGrupo): string
{
    require_once __DIR__ . '/../backend/escala_live.php';
    $l = trim($arg) !== '' ? wcNormalizarLiga(trim($arg)) : null;
    if (!$l) {
        [, $l, , $erro] = wcEscalaLiga($pdo, '', $deQuem, $ligaDoGrupo);
        // Sem cadastro dá pra ver assim mesmo: ver não muda nada, e exigir
        // telefone certo pra LER seria barrar por nada.
        if ($erro) $l = strtoupper((string)($ligaDoGrupo ?? '')) ?: 'ELITE';
    }
    return escalaTextoVer($pdo, $l);
}

/** /escala — abre a chamada no grupo, na mão. */
function wcEscalaChamar(PDO $pdo, string $arg, string $deQuem, ?string $ligaDoGrupo): string
{
    require_once __DIR__ . '/../backend/escala_live.php';
    $l = trim($arg) !== '' ? wcNormalizarLiga(trim($arg)) : null;
    if (!$l) {
        [, $l, , $erro] = wcEscalaLiga($pdo, '', $deQuem, $ligaDoGrupo);
        if ($erro) $l = strtoupper((string)($ligaDoGrupo ?? '')) ?: 'ELITE';
    }
    return escalaTextoChamada($pdo, $l);
}

function wcTrocas(PDO $pdo, string $termo, ?string $ligaDoGrupo): string
{
    // O argumento aceita LIGA ou TIME. A liga é testada primeiro porque
    // "RISE" e "NEXT" são palavras curtas que podem casar com apelido de
    // franquia — e quem digita /trocas RISE quer a liga.
    $liga = $termo !== '' ? wcNormalizarLiga($termo) : $ligaDoGrupo;
    $time = null;

    if ($termo !== '' && !$liga) {
        [$t, $erro] = wcResolverTime($pdo, $termo, $ligaDoGrupo);
        if ($erro) return $erro;   // "Não achei time com ..." já é a resposta
        $time = $t;
        $liga = $t['league'] ?? null;
    }

    // Com time, o filtro é o time (dos dois lados — quem propôs e quem
    // topou). Sem time, é a liga.
    if ($time) {
        $filtro  = ' AND (t.from_team_id = ? OR t.to_team_id = ?)';
        $params  = [(int)$time['id'], (int)$time['id']];
    } else {
        $filtro  = $liga ? ' AND t.league = ?' : '';
        $params  = $liga ? [$liga] : [];
    }

    // SÓ A SPRINT ABERTA. Troca de edição passada não é notícia — é
    // história, e história tem a sala de troféus e a página de trades. Aqui
    // é "o que andou acontecendo", e o que aconteceu há duas sprints não
    // andou acontecendo.
    //
    // O recorte é por DATA porque trade não tem season_id, igual às
    // estatísticas. Sem liga definida não há sprint pra olhar, e aí o
    // filtro não entra — mostrar tudo é melhor que mostrar nada.
    $inicioSprint = null;
    if ($liga) {
        try {
            $stS = $pdo->prepare("SELECT MAX(start_date) FROM sprints
                                   WHERE league = ? AND status = 'active'");
            $stS->execute([$liga]);
            $inicioSprint = $stS->fetchColumn() ?: null;
        } catch (Throwable $e) { /* sem tabela de edição: mostra tudo */ }
    }
    if ($inicioSprint) {
        $filtro  .= ' AND t.created_at >= ?';
        $params[] = $inicioSprint;
    }

    $st = $pdo->prepare("
        SELECT t.id, t.league, t.updated_at, '1x1' AS tipo, t.from_team_id, t.to_team_id,
               de.city AS de_city, de.name AS de_name,
               pra.city AS pra_city, pra.name AS pra_name
        FROM trades t
        JOIN teams de  ON de.id  = t.from_team_id
        JOIN teams pra ON pra.id = t.to_team_id
        WHERE t.status = 'accepted' {$filtro}
        ORDER BY t.updated_at DESC, t.id DESC
        LIMIT " . WC_TROCAS_QUANTAS . "
    ");
    $st->execute($params);
    $trocas = $st->fetchAll(PDO::FETCH_ASSOC);

    // As trocas de vários times vivem numa tabela separada (mesma origem
    // do botão "copiar trades" do admin) — sem isso o /trocas do bot nunca
    // mostrava as multi, só as 1x1.
    $multis = [];
    try {
        // Na multi o time não está na linha da troca, está nos ITENS — daí o
        // EXISTS. Sem ele, /trocas <time> traria as multi de todo mundo
        // misturadas com as trocas do time pedido.
        if ($time) {
            $filtroM = ' AND EXISTS (SELECT 1 FROM multi_trade_items mi
                                      WHERE mi.trade_id = mt.id
                                        AND (mi.from_team_id = ? OR mi.to_team_id = ?))';
            $paramsM = [(int)$time['id'], (int)$time['id']];
        } else {
            $filtroM = $liga ? ' AND mt.league = ?' : '';
            $paramsM = $liga ? [$liga] : [];
        }
        if ($inicioSprint) {
            $filtroM  .= ' AND mt.created_at >= ?';
            $paramsM[] = $inicioSprint;
        }
        $stM = $pdo->prepare("
            SELECT mt.id, mt.league, mt.updated_at, 'multi' AS tipo
            FROM multi_trades mt
            WHERE mt.status = 'accepted' {$filtroM}
            ORDER BY mt.updated_at DESC, mt.id DESC
            LIMIT " . WC_TROCAS_QUANTAS . "
        ");
        $stM->execute($paramsM);
        $multis = $stM->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { /* liga sem multi_trades ainda: a lista vale só com as 1x1 */ }

    // As duas listas vêm com o teto cada uma, e o corte final é sobre a
    // JUNÇÃO — senão uma trade 1x1 recente ficaria de fora por causa de
    // três multi mais antigas que já encheram a cota.
    $todas = array_merge($trocas, $multis);
    usort($todas, fn($a, $b) => strtotime((string)$b['updated_at']) <=> strtotime((string)$a['updated_at']));
    $todas = array_slice($todas, 0, WC_TROCAS_QUANTAS);

    $deQuem = $time ? wcNomeDoTime($time) : ($liga ?: '');

    if (!$todas) {
        // "nesta edição" e não "ainda": o time pode ter dez trocas na edição
        // passada, e dizer "ainda" mandaria a pessoa procurar defeito.
        return 'Nenhuma troca aprovada' . ($deQuem ? " do {$deQuem}" : '')
             . ($inicioSprint ? ' nesta edição.' : ' ainda.');
    }

    $txt = '*Últimas trocas' . ($deQuem ? " — {$deQuem}" : '') . "*\n";
    foreach ($todas as $t) {
        // A liga só aparece por troca quando o pedido não fixou nenhuma —
        // com time ou liga escolhida, ela já está no cabeçalho.
        $sufixoLiga = ($liga || $time) ? '' : ' _' . $t['league'] . '_';

        if ($t['tipo'] === 'multi') {
            $porTime = wcItensMultiPorTime($pdo, (int)$t['id'], (string)($t['league'] ?? ''));
            $txt .= "\n*Troca de " . count($porTime) . " times*{$sufixoLiga}\n";
            foreach ($porTime as $time => $itens) {
                $txt .= "{$time} recebe:\n" . ($itens ? implode("\n", $itens) : 'nada') . "\n\n";
            }
            $txt = rtrim($txt) . "\n";
            continue;
        }

        [$vai, $vem] = wcLinhasDaTroca($pdo, (int)$t['id'], (int)$t['from_team_id'],
                                      (int)$t['to_team_id'], (string)($t['league'] ?? ''));
        $deNome  = wcNomeDoTime(['city' => $t['de_city'],  'name' => $t['de_name']]);
        $praNome = wcNomeDoTime(['city' => $t['pra_city'], 'name' => $t['pra_name']]);

        // Um item por linha, "Time envia:" dos dois lados (pedido da liga).
        $txt .= "\n*{$deNome} ⇄ {$praNome}*{$sufixoLiga}\n"
              . "{$deNome} envia:\n" . ($vai ? implode("\n", $vai) : 'nada') . "\n\n"
              . "{$praNome} envia:\n" . ($vem ? implode("\n", $vem) : 'nada') . "\n";
    }
    return rtrim($txt);
}

function wcComparar(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): string
{
    // Aceita "x", "vs", "versus" ou "e" como separador — o pessoal digita
    // qualquer um dos quatro.
    $partes = preg_split('/\s+(?:x|vs\.?|versus|e)\s+/iu', $termo, 2);
    if (count($partes) < 2 || trim($partes[0]) === '' || trim($partes[1]) === '') {
        return "Use assim: /comparar lebron x tatum";
    }

    $ovr = wcColunaOvr($pdo);
    $ordem = wcOrdemLiga($ligaDoGrupo);
    $achar = function (string $nome) use ($pdo, $ovr, $ordem) {
        $st = $pdo->prepare("
            SELECT p.id, p.name, p.age, p.height, p.position, p.{$ovr} AS ovr, p.seasons_in_league,
                   p.team_id, COALESCE(p.is_lenda,0) AS is_lenda,
                   " . wcColunasSkill('p') . ",
                   t.city, t.name AS team_name, t.league
            FROM players p JOIN teams t ON t.id = p.team_id
            WHERE p.name LIKE ? ORDER BY {$ordem}, p.{$ovr} DESC LIMIT 1
        ");
        $st->execute(['%' . trim($nome) . '%']);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    };

    $a = $achar($partes[0]);
    $b = $achar($partes[1]);
    if (!$a) return 'Não achei jogador com "' . trim($partes[0]) . '".';
    if (!$b) return 'Não achei jogador com "' . trim($partes[1]) . '".';
    if ((int)$a['id'] === (int)$b['id']) return 'Os dois nomes acharam o mesmo jogador (' . $a['name'] . ').';

    $salario = function (array $p) use ($pdo): ?int {
        if (!wcLigaEmSalario($pdo, (string)$p['league'])) return null;
        foreach ((getTeamCapSummary($pdo, (int)$p['team_id'])['roster'] ?? []) as $r) {
            if ((int)$r['id'] === (int)$p['id']) return (int)$r['total_salary'];
        }
        return null;
    };
    $sa = $salario($a); $sb = $salario($b);

    /* Marca quem leva em cada quesito — é o que a pessoa quer ver de relance.
       O ✅ virou NEGRITO no próprio valor: com dez linhas de skills mais sete
       de números, a coluna de check tomava a mensagem inteira e o olho parava
       nos emojis em vez de parar nos números. Em negrito, quem ganhou salta
       sem que nada seja acrescentado à linha.

       $m devolve um marcador vazio ou não-vazio; quem transforma em negrito é
       o $linha, que é por onde TODAS as linhas passam — assim números e
       skills marcam do mesmo jeito. */
    $m = fn($x, $y, bool $maiorGanha = true) => $x === $y ? '' : (($maiorGanha ? $x > $y : $x < $y) ? '*' : '');

    $linha = function (string $rotulo, $va, $vb, string $sufA = '', string $sufB = '') {
        $destaque = fn($v, $marca) => $marca !== '' ? '*' . $v . '*' : (string)$v;
        return "{$rotulo}: {$destaque($va, $sufA)}  |  {$destaque($vb, $sufB)}\n";
    };

    $txt = '*' . $a['name'] . '*' . (!empty($a['is_lenda']) ? ' 👑' : '')
         . "\n_vs_\n"
         . '*' . $b['name'] . '*' . (!empty($b['is_lenda']) ? ' 👑' : '') . "\n\n"
         . $linha('OVR', $a['ovr'], $b['ovr'], $m((int)$a['ovr'], (int)$b['ovr']), $m((int)$b['ovr'], (int)$a['ovr']))
         // Mais novo é vantagem: por isso este compara ao contrário.
         . $linha('Idade', $a['age'] . ' anos', $b['age'] . ' anos',
                  $m((int)$a['age'], (int)$b['age'], false), $m((int)$b['age'], (int)$a['age'], false))
         . $linha('Posição', $a['position'], $b['position'])
         . (($a['height'] || $b['height']) ? $linha('Altura', $a['height'] ?: '—', $b['height'] ?: '—') : '')
         . $linha('Temporadas', (int)$a['seasons_in_league'], (int)$b['seasons_in_league']);

    if ($sa !== null || $sb !== null) {
        // Salário menor é vantagem, mas só compara quando os dois têm.
        $txt .= $linha('Salário', $sa !== null ? $sa . 'M' : '—', $sb !== null ? $sb . 'M' : '—',
            ($sa !== null && $sb !== null) ? $m($sa, $sb, false) : '',
            ($sa !== null && $sb !== null) ? $m($sb, $sa, false) : '');
    }

    // ── Números da temporada ─────────────────────────────────────────────
    $ea = wcStatsDoJogador($pdo, (int)$a['id']);
    $eb = wcStatsDoJogador($pdo, (int)$b['id']);
    if ($ea || $eb) {
        // Se cada um tem lançamento de uma temporada diferente, dizer qual —
        // senão a comparação parece do mesmo ano e não é.
        $mesmaTemp = $ea && $eb && (int)$ea['season_number'] === (int)$eb['season_number'];
        // Mesmo motivo do /jogador: é sempre a última temporada COM lançamento,
        // não a que está rolando. Quando cada um parou num ano diferente, aí
        // sim vale dizer — senão a comparação parece do mesmo ano e não é.
        $txt .= "\n📊 *" . ($mesmaTemp
                    ? 'Última temporada'
                    : 'Última temporada de cada um') . "*\n";

        // JOGOS abre a lista: 28 pontos em 4 jogos e 28 em 60 são carreiras
        // diferentes, e sem essa linha as médias abaixo pareciam comparáveis
        // de cara. Vem primeiro porque é o que qualifica todo o resto.
        foreach ([['games','Jogos'],
                  ['pts_pg','Pontos'], ['reb_pg','Rebotes'], ['ast_pg','Assist.'],
                  ['stl_pg','Roubos'], ['blk_pg','Tocos'], ['min_pg','Minutos'],
                  ['fg_pct','FG%']] as [$campo, $rot]) {
            // FG% pode estar em branco em quem foi lançado antes da coluna
            // existir: aí a linha some, em vez de mostrar 0% como se ele
            // tivesse errado tudo.
            $va = ($ea && $ea[$campo] !== null) ? (float)$ea[$campo] : null;
            $vb = ($eb && $eb[$campo] !== null) ? (float)$eb[$campo] : null;
            if ($va === null && $vb === null) continue;
            // Jogos é contagem, não média: sai inteiro. wcNum daria "60.0
            // jogos", que se lê como se meio jogo existisse.
            $fmt = $campo === 'games'
                ? fn($v) => (string)(int)$v
                : ($campo === 'fg_pct' ? fn($v) => wcNum($v) . '%' : fn($v) => wcNum($v));
            $txt .= $linha($rot,
                $va !== null ? $fmt($va) : '—',
                $vb !== null ? $fmt($vb) : '—',
                ($va !== null && $vb !== null) ? $m($va, $vb) : '',
                ($va !== null && $vb !== null) ? $m($vb, $va) : '');
        }
        if (!$mesmaTemp) {
            $txt .= '_' . ($ea ? 'T' . (int)$ea['season_number'] : 'sem dados')
                  . ' · ' . ($eb ? 'T' . (int)$eb['season_number'] : 'sem dados') . "_\n";
        }
    }

    // ── Skills ───────────────────────────────────────────────────────────
    $ska = wcSkillsDoJogador($a);
    $skb = wcSkillsDoJogador($b);
    if ($ska && !$skb) {
        // Dez linhas de "A+ | —" não comparam nada, só ocupam a tela.
        $txt .= "\n_" . $b['name'] . " ainda não tem skills cadastradas._\n";
    } elseif ($skb && !$ska) {
        $txt .= "\n_" . $a['name'] . " ainda não tem skills cadastradas._\n";
    } elseif ($ska && $skb) {
        $txt .= "\n⭐ *Skills*\n";
        foreach (WC_SKILLS as $rotulo) {
            $va = $ska[$rotulo] ?? null;
            $vb = $skb[$rotulo] ?? null;
            if ($va === null && $vb === null) continue;
            // Compara pela nota numérica: sem isso "A" e "B+" seriam só textos.
            $na = wcNotaSkill($va);
            $nb = wcNotaSkill($vb);
            $podeComparar = $na !== null && $nb !== null;
            $txt .= $linha($rotulo, $va ?? '—', $vb ?? '—',
                $podeComparar ? $m($na, $nb) : '',
                $podeComparar ? $m($nb, $na) : '');
        }
    }

    $txt .= "\n" . wcNomeDoTime($a) . ' (' . $a['league'] . ')'
          . '  |  ' . wcNomeDoTime($b) . ' (' . $b['league'] . ')';
    return $txt;
}

/**
 * Títulos do time na edição (sprint) atual da liga dele.
 *
 * O campeão de uma temporada é gravado em DOIS lugares — playoff_results
 * (position='champion') e season_history (champion_team_id) — e nem sempre nos
 * dois. Conto das duas fontes deduplicando por temporada: assim funciona seja
 * qual for a que o admin usou, e uma temporada registrada nas duas não vira
 * dois títulos.
 *
 * Retorna ['titulos' => int, 'edicao' => int|null].
 */
function wcTitulosNaEdicao(PDO $pdo, int $teamId, string $league): array
{
    try {
        $st = $pdo->prepare("SELECT id, sprint_number FROM sprints
                             WHERE league = ?
                             ORDER BY (status = 'active') DESC, sprint_number DESC
                             LIMIT 1");
        $st->execute([$league]);
        $sprint = $st->fetch(PDO::FETCH_ASSOC);
        if (!$sprint) return ['titulos' => 0, 'edicao' => null];

        $st = $pdo->prepare("
            SELECT COUNT(DISTINCT s.id)
            FROM seasons s
            WHERE s.sprint_id = ?
              AND (EXISTS (SELECT 1 FROM playoff_results pr
                           WHERE pr.season_id = s.id AND pr.team_id = ? AND pr.position = 'champion')
                OR EXISTS (SELECT 1 FROM season_history sh
                           WHERE sh.season_id = s.id AND sh.champion_team_id = ?))
        ");
        $st->execute([(int)$sprint['id'], $teamId, $teamId]);

        return ['titulos' => (int)$st->fetchColumn(), 'edicao' => (int)$sprint['sprint_number']];
    } catch (Throwable $e) {
        // Tabela de playoffs ausente num banco antigo não pode derrubar a
        // comparação inteira — a linha some e o resto continua.
        error_log('[whatsapp-cmd] titulos: ' . $e->getMessage());
        return ['titulos' => 0, 'edicao' => null];
    }
}

/**
 * Quantas séries de playoff o time venceu, e até onde chegou de melhor.
 *
 * O banco guarda só ONDE o time parou (playoff_results.position), não quantas
 * séries ganhou — mas dá pra derivar: quem perdeu na 1ª rodada ganhou zero
 * séries, quem caiu na 2ª ganhou uma, e assim por diante até o campeão com
 * quatro. É a mesma contagem que qualquer um faria de cabeça.
 */
function wcPlayoffsNaEdicao(PDO $pdo, int $teamId, ?int $sprintId): array
{
    $SERIES = ['first_round' => 0, 'second_round' => 1, 'conference_final' => 2,
               'runner_up' => 3, 'champion' => 4];
    $NOME   = ['first_round' => '1ª rodada', 'second_round' => 'semi de conf.',
               'conference_final' => 'final de conf.', 'runner_up' => 'vice', 'champion' => 'campeão'];

    $out = ['series' => 0, 'melhor' => null, 'aparicoes' => 0];
    if (!$sprintId) return $out;

    try {
        $st = $pdo->prepare("
            SELECT pr.position
            FROM playoff_results pr
            JOIN seasons s ON s.id = pr.season_id
            WHERE pr.team_id = ? AND s.sprint_id = ?
        ");
        $st->execute([$teamId, $sprintId]);
        $melhorValor = -1;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pos) {
            if (!isset($SERIES[$pos])) continue;
            $out['series'] += $SERIES[$pos];
            $out['aparicoes']++;
            if ($SERIES[$pos] > $melhorValor) { $melhorValor = $SERIES[$pos]; $out['melhor'] = $NOME[$pos]; }
        }
    } catch (Throwable $e) {
        error_log('[whatsapp-cmd] playoffs: ' . $e->getMessage());
    }
    return $out;
}

/** Sprint (edição) atual da liga. */
function wcSprintAtual(PDO $pdo, string $league): ?array
{
    try {
        $st = $pdo->prepare("SELECT id, sprint_number FROM sprints WHERE league = ?
                             ORDER BY (status = 'active') DESC, sprint_number DESC LIMIT 1");
        $st->execute([$league]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * O que só existe ENTRE os dois: trocas que fizeram um com o outro.
 *
 * Numa comparação de times isso é o dado mais específico que dá pra dar — e é
 * o que costuma render discussão no grupo.
 */
function wcEntreOsDois(PDO $pdo, int $aId, int $bId): array
{
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM trades
                             WHERE status = 'accepted'
                               AND ((from_team_id = ? AND to_team_id = ?)
                                 OR (from_team_id = ? AND to_team_id = ?))");
        $st->execute([$aId, $bId, $bId, $aId]);
        return ['trocas' => (int)$st->fetchColumn()];
    } catch (Throwable $e) {
        return ['trocas' => 0];
    }
}

function wcCompararTimes(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): string
{
    // Só x/vs/versus aqui. O /comparar de jogador também aceita "e", mas nome
    // de time tem muito mais chance de conter " e " no meio e ser partido no
    // lugar errado.
    $partes = preg_split('/\s+(?:x|vs\.?|versus)\s+/iu', $termo, 2);
    if (count($partes) < 2 || trim($partes[0]) === '' || trim($partes[1]) === '') {
        return "Use assim: /comparartime lakers x celtics";
    }

    [$a, $erroA] = wcResolverTime($pdo, trim($partes[0]), $ligaDoGrupo);
    if ($erroA) return $erroA;
    [$b, $erroB] = wcResolverTime($pdo, trim($partes[1]), $ligaDoGrupo);
    if ($erroB) return $erroB;
    if ((int)$a['id'] === (int)$b['id']) return 'Os dois nomes acharam o mesmo time (' . wcNomeDoTime($a) . ').';

    $ovr = wcColunaOvr($pdo);
    $stElenco = $pdo->prepare("SELECT name, {$ovr} AS ovr, age, COALESCE(is_lenda,0) AS is_lenda
                               FROM players WHERE team_id = ? ORDER BY {$ovr} DESC");

    $medir = function (array $t) use ($pdo, $stElenco) {
        $stElenco->execute([(int)$t['id']]);
        $elenco = $stElenco->fetchAll(PDO::FETCH_ASSOC);
        $ovrs = array_map(fn($p) => (int)$p['ovr'], $elenco);
        $idades = array_map(fn($p) => (int)$p['age'], $elenco);

        $m = [
            'elenco'  => count($elenco),
            'melhor'  => $ovrs ? max($ovrs) : 0,
            // Soma dos CAP_TOP_N melhores é o que vale de CAP fora da ELITE — comparar
            // por aí diz mais que a média do elenco inteiro, que afunda com
            // quem tem banco grande.
            'topn'    => array_sum(array_slice($ovrs, 0, CAP_TOP_N)),
            'idade'   => $idades ? round(array_sum($idades) / count($idades), 1) : 0,
            'lendas'  => count(array_filter($elenco, fn($p) => !empty($p['is_lenda']))),
            'nomes'   => array_slice(array_map(fn($p) => $p['name'] . ' (' . $p['ovr'] . ')', $elenco), 0, 3),
            'folha'   => null,
        ];

        if (wcLigaEmSalario($pdo, (string)$t['league'])) {
            $cap = getTeamCapSummary($pdo, (int)$t['id']);
            $m['folha'] = (int)$cap['payroll'];
            $m['espaco'] = (int)$cap['space'];
        }

        /* Mesma régua da linha "picks na mão do outro": 1ª rodada e draft
           que ainda vem. @see wcFiltroDePicks */
        $f = wcFiltroDePicks($pdo, (string)($t['league'] ?? ''));
        $st = $pdo->prepare("SELECT COUNT(*) FROM picks WHERE team_id = ?{$f['sql']}");
        $st->execute(array_merge([(int)$t['id']], $f['par']));
        $m['picks'] = (int)$st->fetchColumn();

        $m += wcTitulosNaEdicao($pdo, (int)$t['id'], (string)$t['league']);

        $sprint = wcSprintAtual($pdo, (string)$t['league']);
        $m['playoffs'] = wcPlayoffsNaEdicao($pdo, (int)$t['id'], $sprint ? (int)$sprint['id'] : null);

        // A posição na tabela, e não a campanha: vitórias e derrotas não são
        // cadastradas, então a linha vinha "0-0 x 0-0" pra qualquer dupla.
        $temp = wcTemporadaAtiva($pdo, (string)$t['league']);
        $m['posto'] = null;
        if ($temp) {
            $st = $pdo->prepare("SELECT position FROM season_standings WHERE season_id = ? AND team_id = ?");
            $st->execute([(int)$temp['id'], (int)$t['id']]);
            $p = $st->fetchColumn();
            if ($p) $m['posto'] = (int)$p;
        }
        return $m;
    };

    $ma = $medir($a);
    $mb = $medir($b);

    $marca = fn($x, $y, bool $maiorGanha = true) => $x === $y ? '' : (($maiorGanha ? $x > $y : $x < $y) ? ' ✅' : '');
    $linha = fn(string $r, $va, $vb, string $sa = '', string $sb = '') => "{$r}: {$va}{$sa}  |  {$vb}{$sb}\n";

    $txt = '*' . wcNomeDoTime($a) . '*' . "\n_vs_\n" . '*' . wcNomeDoTime($b) . "*\n";
    if ($a['league'] !== $b['league']) $txt .= "_{$a['league']} · {$b['league']}_\n";
    $txt .= "\n";

    // Título vem primeiro: é o que decide discussão. O rótulo diz de qual
    // edição, senão "2 títulos" parece ser de sempre — e quando os times são de
    // ligas diferentes, cada um está numa edição com número próprio.
    if ($ma['edicao'] !== null || $mb['edicao'] !== null) {
        $ed = ($ma['edicao'] !== null && $ma['edicao'] === $mb['edicao'])
            ? 'Títulos (edição ' . $ma['edicao'] . ')'
            : 'Títulos na edição';
        $txt .= $linha($ed, $ma['titulos'] . ($ma['edicao'] !== null && $ma['edicao'] !== $mb['edicao'] ? ' (ed. ' . $ma['edicao'] . ')' : ''),
                            $mb['titulos'] . ($mb['edicao'] !== null && $ma['edicao'] !== $mb['edicao'] ? ' (ed. ' . $mb['edicao'] . ')' : ''),
                       $marca($ma['titulos'], $mb['titulos']), $marca($mb['titulos'], $ma['titulos']));
    }

    $txt .= $linha('Melhor jogador', $ma['melhor'], $mb['melhor'], $marca($ma['melhor'], $mb['melhor']), $marca($mb['melhor'], $ma['melhor']))
        . $linha('Soma top ' . CAP_TOP_N, $ma['topn'], $mb['topn'], $marca($ma['topn'], $mb['topn']), $marca($mb['topn'], $ma['topn']))
        . $linha('Elenco', $ma['elenco'], $mb['elenco'])
        // Elenco mais novo é vantagem: compara ao contrário.
        . $linha('Idade média', $ma['idade'], $mb['idade'], $marca($ma['idade'], $mb['idade'], false), $marca($mb['idade'], $ma['idade'], false))
        . $linha('Picks 1ª rodada', $ma['picks'], $mb['picks'], $marca($ma['picks'], $mb['picks']), $marca($mb['picks'], $ma['picks']));

    if ($ma['lendas'] || $mb['lendas']) {
        $txt .= $linha('Lendas 👑', $ma['lendas'], $mb['lendas'], $marca($ma['lendas'], $mb['lendas']), $marca($mb['lendas'], $ma['lendas']));
    }

    // Folha só compara quando as DUAS ligas cobram em dinheiro — 44M contra
    // "soma de OVR" não é comparação, é confusão.
    if ($ma['folha'] !== null && $mb['folha'] !== null) {
        // Folha vai sem ✅ de propósito: folha alta não é defeito, é elenco
        // caro. Quem diz quem está melhor de dinheiro é o espaço — e marcar os
        // dois seria a mesma informação repetida ao contrário.
        $txt .= $linha('Folha', $ma['folha'] . 'M', $mb['folha'] . 'M')
              . $linha('Espaço no cap', $ma['espaco'] . 'M', $mb['espaco'] . 'M',
                       $marca($ma['espaco'], $mb['espaco']), $marca($mb['espaco'], $ma['espaco']));
    }

    if ($ma['posto'] || $mb['posto']) {
        // Posição menor é melhor — daí o `false` no comparador.
        $txt .= $linha('Posição na tabela',
                       $ma['posto'] ? $ma['posto'] . 'º' : '—',
                       $mb['posto'] ? $mb['posto'] . 'º' : '—',
                       $marca($ma['posto'] ?: 99, $mb['posto'] ?: 99, false),
                       $marca($mb['posto'] ?: 99, $ma['posto'] ?: 99, false));
    }

    // ── Playoffs da edição ───────────────────────────────────────────────
    $pa = $ma['playoffs']; $pb = $mb['playoffs'];
    if ($pa['aparicoes'] || $pb['aparicoes']) {
        $txt .= "\n🏀 *Playoffs na edição*\n"
              . $linha('Séries vencidas', $pa['series'], $pb['series'],
                       $marca($pa['series'], $pb['series']), $marca($pb['series'], $pa['series']))
              . $linha('Melhor campanha', $pa['melhor'] ?: 'não foi', $pb['melhor'] ?: 'não foi')
              . $linha('Vezes no mata-mata', $pa['aparicoes'], $pb['aparicoes'],
                       $marca($pa['aparicoes'], $pb['aparicoes']), $marca($pb['aparicoes'], $pa['aparicoes']));
    }

    // ── O que só existe entre os dois ────────────────────────────────────
    $entre = wcEntreOsDois($pdo, (int)$a['id'], (int)$b['id']);
    if ($entre['trocas'] > 0) {
        $txt .= "\n🔁 Já fizeram *" . $entre['trocas'] . ' troca'
              . ($entre['trocas'] === 1 ? '' : 's') . "* entre si.\n";
    }

    $txt .= "\n*Melhores:*\n"
          . '• ' . implode(', ', $ma['nomes'] ?: ['elenco vazio']) . "\n"
          . '• ' . implode(', ', $mb['nomes'] ?: ['elenco vazio']);

    return $txt;
}

/**
 * O histórico que existe SÓ entre dois times.
 *
 * Não há placar jogo a jogo no banco — o app guarda a classificação final da
 * temporada e o resultado de playoff, não o resultado de cada partida. Então
 * "confronto direto" aqui é o que os dois construíram um contra o outro fora
 * de quadra: trocas, quem ficou com pick de quem, e quais jogadores mudaram
 * de lado.
 */
/**
 * ── O QUE CONTA COMO "PICK" NUMA CONTAGEM ────────────────────────────
 *
 * Pedido do Marcos (18/10/2026): "só considere picks de 1 rodada, tipo
 * time tal possui picks do outro".
 *
 * SEGUNDA RODADA NÃO É MOEDA. Na ELITE são 329 picks de 2ª contra 307 de
 * 1ª: contar as duas juntas faz "o Coyotes tem 4 picks do Lions" parecer
 * patrimônio quando pode ser quatro bilhetes de loteria. Quem negocia na
 * liga fala em primeira rodada, e é isso que a frase tem que dizer.
 *
 * E PICK DE DRAFT QUE JÁ ACONTECEU NÃO É PICK. A linha não tinha corte
 * de ano nenhum: das 307 primeiras rodadas da ELITE, 115 são de anos já
 * passados — o bot anunciava como ativo um direito que já virou jogador
 * ou já se perdeu. O corte sai do `anoDeCorteDasPicks`, que é o mesmo
 * que as três telas de pick do site usam; fazer a conta aqui de outro
 * jeito seria a quinta versão do mesmo número.
 *
 * @return array{sql: string, par: array} o pedaço de WHERE e o parâmetro
 */
function wcFiltroDePicks(PDO $pdo, ?string $liga): array
{
    $corte = 0;
    try { $corte = anoDeCorteDasPicks($pdo, $liga); }
    catch (Throwable $e) { error_log('[whatsapp-cmd] corte de picks: ' . $e->getMessage()); }

    $sql = ' AND round = 1';
    $par = [];
    /* Sem corte conhecido a contagem segue sem ele: perder o ano é ruim,
       mas devolver zero pick pra liga inteira é pior. */
    if ($corte > 0) { $sql .= ' AND season_year >= ?'; $par[] = $corte; }
    return ['sql' => $sql, 'par' => $par];
}

function wcHistoricoEntre(PDO $pdo, array $a, array $b): array
{
    $aId = (int)$a['id']; $bId = (int)$b['id'];
    $out = ['trocas' => [], 'picks_a_com_b' => 0, 'picks_b_com_a' => 0,
            'foram' => [], 'vieram' => [], 'picks_foram' => 0, 'picks_vieram' => 0];

    try {
        $st = $pdo->prepare("
            SELECT id, from_team_id, updated_at
            FROM trades
            WHERE status = 'accepted'
              AND ((from_team_id = ? AND to_team_id = ?) OR (from_team_id = ? AND to_team_id = ?))
            ORDER BY updated_at DESC, id DESC
        ");
        $st->execute([$aId, $bId, $bId, $aId]);
        $out['trocas'] = $st->fetchAll(PDO::FETCH_ASSOC);

        // Quem mudou de lado. O item guarda o nome copiado na hora da troca,
        // então continua certo mesmo que o jogador já tenha saído dos dois.
        $stItens = $pdo->prepare("SELECT from_team, player_name, player_ovr, player_age, pick_id
                                  FROM trade_items WHERE trade_id = ?");
        foreach ($out['trocas'] as $t) {
            $stItens->execute([(int)$t['id']]);
            foreach ($stItens->fetchAll(PDO::FETCH_ASSOC) as $i) {
                // from_team=1 é quem PROPÔS a troca. Se o proponente foi o time
                // A, o item saiu de A; senão saiu de B.
                $saiuDeA = ((int)$t['from_team_id'] === $aId) === (bool)$i['from_team'];

                if ($i['pick_id'] !== null) {
                    // Pick vai só na contagem: o /confronto quer o tamanho do
                    // negócio, não o inventário de cada escolha.
                    if ($saiuDeA) $out['picks_foram']++; else $out['picks_vieram']++;
                    continue;
                }
                if ($i['player_name'] === null) continue;

                $j = ['nome' => (string)$i['player_name'],
                      'ovr'  => (int)$i['player_ovr'],
                      'idade'=> (int)$i['player_age']];
                if ($saiuDeA) $out['foram'][] = $j; else $out['vieram'][] = $j;
            }
        }

        // Maior OVR primeiro: é quem conta a história da troca.
        $porOvr = fn($x, $y) => $y['ovr'] <=> $x['ovr'];
        usort($out['foram'], $porOvr);
        usort($out['vieram'], $porOvr);
    } catch (Throwable $e) {
        error_log('[whatsapp-cmd] confronto trocas: ' . $e->getMessage());
    }

    try {
        // Pick de 1ª rodada que nasceu de um, hoje está com o outro e ainda
        // vai acontecer. @see wcFiltroDePicks
        $f = wcFiltroDePicks($pdo, (string)($a['league'] ?? ''));
        $st = $pdo->prepare("SELECT COUNT(*) FROM picks
                               WHERE original_team_id = ? AND team_id = ?{$f['sql']}");
        $st->execute(array_merge([$aId, $bId], $f['par']));
        $out['picks_a_com_b'] = (int)$st->fetchColumn();
        $st->execute(array_merge([$bId, $aId], $f['par']));
        $out['picks_b_com_a'] = (int)$st->fetchColumn();
    } catch (Throwable $e) {
        error_log('[whatsapp-cmd] confronto picks: ' . $e->getMessage());
    }

    return $out;
}

/** "LeBron James" vira "L. James". Nome de uma palavra só fica inteiro. */
function wcNomeCurto(string $nome): string
{
    $p = preg_split('/\s+/u', trim($nome), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (count($p) < 2) return $nome;
    return mb_strtoupper(mb_substr($p[0], 0, 1)) . '. ' . end($p);
}

/**
 * Força do time pela mesma conta do power ranking do Mundo FBA: média e teto
 * de OVR do quinteto, com bônus de juventude e castigo de idade.
 *
 * Refiz a fórmula aqui em vez de importar o mundo-fba.php porque lá ela mora
 * dentro da página, junto de meia dúzia de consultas que o bot não precisa.
 * Se a de lá mudar, esta tem que mudar junto — é o preço de não ter a conta
 * num lugar só.
 */
function wcForcaDoTime(array $elenco, array $peCtx = []): float
{
    // Só Titular e Banco. "Outro" e G-League são reserva de contrato, não
    // rotação — deixar eles contarem premiava quem tem elenco inchado, e
    // um time com quinteto igual perdia pra outro por causa de gente que
    // não entra em quadra.
    $elenco = array_values(array_filter($elenco, function ($p) {
        $r = trim((string)($p['role'] ?? ''));
        return $r === 'Titular' || $r === 'Banco';
    }));

    $cinco = array_values(array_filter(wcQuintetoTitular($elenco)));
    if (!$cinco) return 0.0;

    /* ── O JOGADOR VALE MAIS QUE O OVR DELE ──────────────────────────
       Pedido do Marcos (18/10/2026). A nota de cada um é o OVR corrigido
       pelas letras NA POSIÇÃO dele e pelo que produziu na última
       temporada fechada — um pivô 85 com rebote C- é pior pivô que um 83
       com rebote A, e o OVR sozinho não sabia disso.

       A escala continua sendo a de OVR (60 a 99) pra que o número final
       siga comparável com o que a liga leu até ontem: a nota de 0 a 100
       do módulo volta pra cá como "OVR equivalente".
       @see backend/power_elenco.php */
    $valor = fn(array $p) => peEquivalenteOvr(peNotaDoJogador($p, $peCtx), $peCtx);

    $notas  = array_map($valor, $cinco);
    $idades = array_filter(array_map(fn($p) => (int)$p['age'], $cinco));

    $mediaOvr   = array_sum($notas) / count($notas);
    $tetoOvr    = max($notas);
    $mediaIdade = $idades ? array_sum($idades) / count($idades) : 0;

    $juventude = $mediaIdade > 0 ? max(0, 30 - $mediaIdade) : 0;
    $castigo   = $mediaIdade > 32 ? ($mediaIdade - 32) * 1.8 : 0;

    /* O BANCO QUASE NÃO PESA — pedido do Marcos (18/10/2026): "o banco
       deve pesar pouquíssimo, tipo quase nada".

       Ele continua na conta, e não zerado, por um motivo só: sem nada
       atrás, dois times com o mesmo quinteto e elencos completamente
       diferentes empatam, e isso é visivelmente falso. Mas o peso caiu
       de 0,5 pra 0,06 — o banco agora move décimos, que é o tamanho que
       ele tem numa pergunta sobre quem é favorito. Antes três reservas
       bons valiam quase um titular.

       Só os TRÊS melhores de fora do quinteto: rotação de verdade é
       isso, e somar o elenco inteiro faria o 15º diluir quem joga. */
    $idsCinco = array_flip(array_map(fn($p) => (int)$p['id'], $cinco));
    $banco = [];
    foreach ($elenco as $p) {
        if (isset($idsCinco[(int)($p['id'] ?? 0)])) continue;
        $banco[] = $valor($p);
    }
    rsort($banco);
    $banco = array_slice($banco, 0, 3);
    $mediaBanco = $banco ? array_sum($banco) / count($banco) : 0;

    $score = ($mediaOvr * 1.6) + ($tetoOvr * 0.6) + ($mediaBanco * 0.06)
           + ($juventude * 0.8) - $castigo;
    if ($tetoOvr >= 89) $score += 2.0;                        // tem franquia
    if (count($cinco) < 5) $score -= (5 - count($cinco)) * 1.2;

    return round($score, 1);
}

/**
 * O palpite. Não existe adivinhação aqui: é regra sobre número.
 *
 * A força do elenco diz quem entra favorito; o retrospecto de playoff diz se
 * a história concorda. Quando os dois discordam é onde mora a zebra, e é esse
 * caso que ganha a frase mais interessante — time melhor no papel que já
 * apanhou do outro no mata-mata é a melhor história que estes dados contam.
 */
function wcPalpite(string $nomeA, string $nomeB, float $fA, float $fB, array $duelo, array $h): string
{
    // Palpite sem escolher lado nao e palpite: nunca sai empate. Quando a
    // forca da igual, quem ja passou pelo outro no playoff leva o voto; se nem
    // isso desempata, fica com o time perguntado primeiro.
    $margem = abs($fA - $fB);
    $aFavorito = $fA > $fB
        || ($fA === $fB && (int)$duelo['a'] >= (int)$duelo['b']);

    $favorito = $aFavorito ? $nomeA : $nomeB;

    if ($margem < 2.5) {
        $veredito = "Dá pra jogar cara ou coroa, mas eu fico com o *{$favorito}*";
    } elseif ($margem < 6) {
        $veredito = "*{$favorito}* leva, mas apertado";
    } elseif ($margem < 12) {
        $veredito = "*{$favorito}* entra favorito";
    } else {
        $veredito = "*{$favorito}* ganha sem sustos";
    }

    /*
     * SÓ O PALPITE.
     *
     * Saíram daqui o placar previsto e o parágrafo de retrospecto. O placar
     * dava ares de previsão ao que é chute, e o retrospecto já está na
     * mensagem, em "Já se enfrentaram no playoff" — repetir em prosa era
     * dizer duas vezes a mesma coisa, uma delas mais comprida.
     *
     * O veredito continua carregando a margem: "sem sustos" e "cara ou
     * coroa" dizem o quanto é apertado sem precisar de número.
     */
    return "\n🔮 *Palpite*\n" . $veredito . '.';
}

function wcConfronto(PDO $pdo, string $termo, ?string $ligaDoGrupo = null): string
{
    $partes = preg_split('/\s+(?:x|vs\.?|versus)\s+/iu', $termo, 2);
    if (count($partes) < 2 || trim($partes[0]) === '' || trim($partes[1]) === '') {
        return "Use assim: /confronto lakers x celtics";
    }

    [$a, $erroA] = wcResolverTime($pdo, trim($partes[0]), $ligaDoGrupo);
    if ($erroA) return $erroA;
    [$b, $erroB] = wcResolverTime($pdo, trim($partes[1]), $ligaDoGrupo);
    if ($erroB) return $erroB;
    if ((int)$a['id'] === (int)$b['id']) return 'Os dois nomes acharam o mesmo time (' . wcNomeDoTime($a) . ').';

    $nomeA = wcNomeDoTime($a); $nomeB = wcNomeDoTime($b);
    $h = wcHistoricoEntre($pdo, $a, $b);

    $txt = "⚔️ *{$nomeA}*\n_contra_\n*{$nomeB}*\n";

    /* ── Campanha e playoffs, lado a lado ─────────────────────────────────
     *
     * Quem está na frente sai em NEGRITO, e não com um ✅. O certinho lia
     * como "conferido" numa lista onde nada precisa ser conferido, e com uma
     * linha embaixo da outra virava uma coluna de símbolos. O negrito é o
     * mesmo destaque que o resto da mensagem já usa. */
    $forte = fn($x, $y) => $x > $y ? '*' . $x . '*' : (string)$x;
    $linha = fn(string $r, $va, $vb) => "{$r}: {$va}  |  {$vb}\n";

    $tA = wcTitulosNaEdicao($pdo, (int)$a['id'], (string)$a['league']);
    $tB = wcTitulosNaEdicao($pdo, (int)$b['id'], (string)$b['league']);
    $spA = wcSprintAtual($pdo, (string)$a['league']);
    $spB = wcSprintAtual($pdo, (string)$b['league']);
    $pA = wcPlayoffsNaEdicao($pdo, (int)$a['id'], $spA ? (int)$spA['id'] : null);
    $pB = wcPlayoffsNaEdicao($pdo, (int)$b['id'], $spB ? (int)$spB['id'] : null);

    /* Sem linha de "Confrontos" aqui: o bloco "Já se enfrentaram no playoff",
       mais abaixo, já dá o placar em séries E a lista de cada uma, com
       temporada, fase e resultado. Duas contagens da mesma coisa na mesma
       mensagem, uma delas mais pobre, só criava a chance de se contradizerem
       — e se contradiziam, porque esta recortava pela edição atual e aquela
       olha o histórico inteiro. */
    $txt .= "\n🏆 *Na edição atual*\n"
          . $linha('Títulos', $forte($tA['titulos'], $tB['titulos']), $forte($tB['titulos'], $tA['titulos']))
          . $linha('Séries de playoff', $forte($pA['series'], $pB['series']), $forte($pB['series'], $pA['series']))
          . $linha('Melhor campanha', $pA['melhor'] ?: 'não foi', $pB['melhor'] ?: 'não foi')
          /*
           * SÓ O TOTAL DE NEGOCIAÇÕES.
           *
           * Antes havia um bloco inteiro pra isso, com a data da última troca
           * e três nomes de cada lado. Num grupo de WhatsApp aquilo era meia
           * tela pra dizer o que cabe num número — e a última troca não é o
           * que se pergunta: o que se pergunta é se os dois se falam.
           */
          . 'Negociações entre eles: ' . count($h['trocas']) . "\n";

    // ── Mano a mano: vaga por vaga do quinteto ──────────────────────────
    //
    // O quinteto é o mesmo que o /time mostra (wcQuintetoTitular), então o
    // bot não inventa uma escalação diferente da que o GM vê no comando dele.
    //
    // Os OVRs ficam colados no separador — lado A com o número depois do
    // nome, lado B com o número antes — porque a comparação é entre eles, e
    // ler dois números grudados é mais rápido que caçá-los nas pontas.
    $ovrCol = wcColunaOvr($pdo);
    /* A MESMA FICHA QUE O /power LÊ. Faltavam três coisas aqui: o `id`,
       sem o qual o wcForcaDoTime não sabia separar o banco do quinteto e
       simplesmente não contava banco nenhum; as letras; e a estatística
       da última temporada fechada. Os dois comandos dizem a força do
       mesmo time, então têm que ler o mesmo jogador.
       @see backend/power_elenco.php */
    $elencoDe = function (int $id) use ($pdo, $ovrCol): array {
        $lug = wcColLugar($pdo);
        $st = $pdo->prepare("
            SELECT p.id, p.name, p.position, p.secondary_position{$lug},
                   p.role, p.age, p.{$ovrCol} AS ovr, " . sistemaColunasSql('p') . ",
                   ps.games AS pe_games, ps.pts_pg AS pe_pts, ps.reb_pg AS pe_reb,
                   ps.ast_pg AS pe_ast, ps.stl_pg AS pe_stl, ps.blk_pg AS pe_blk
              FROM players p
              JOIN teams t ON t.id = p.team_id
         LEFT JOIN player_season_stats ps
                ON ps.player_id = p.id AND ps.season_id = (
                     SELECT s.id FROM seasons s
                       JOIN sprints sp ON sp.id = s.sprint_id AND sp.status = 'active'
                      WHERE s.league = t.league AND s.status = 'completed'
                   ORDER BY s.start_date DESC LIMIT 1)
             WHERE p.team_id = ?
          ORDER BY p.{$ovrCol} DESC");
        $st->execute([$id]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    };
    $elencoA = $elencoDe((int)$a['id']);
    $elencoB = $elencoDe((int)$b['id']);
    $qA = wcQuintetoTitular($elencoA);
    $qB = wcQuintetoTitular($elencoB);

    $txt .= "\n🆚 *Mano a mano*\n";
    $vitA = 0; $vitB = 0;
    foreach ($qA as $vaga => $pa) {
        $pb = $qB[$vaga] ?? null;
        if (!$pa && !$pb) continue;

        $oa = $pa ? (int)$pa['ovr'] : null;
        $ob = $pb ? (int)$pb['ovr'] : null;
        if ($oa !== null && $ob !== null) {
            if ($oa > $ob) $vitA++;
            elseif ($ob > $oa) $vitB++;
        }
        // Quem leva a vaga sai em negrito. Empate não marca ninguém.
        $ladoA = $pa ? wcNomeCurto((string)$pa['name']) . " {$oa}" : '_vazio_';
        $ladoB = $pb ? "{$ob} " . wcNomeCurto((string)$pb['name']) : '_vazio_';
        if ($oa !== null && $ob !== null) {
            if ($oa > $ob)      $ladoA = "*{$ladoA}*";
            elseif ($ob > $oa)  $ladoB = "*{$ladoB}*";
        }

        $txt .= "{$vaga}: {$ladoA}  |  {$ladoB}\n";
    }
    if ($vitA || $vitB) {
        $txt .= $vitA === $vitB
            ? "_Empate no quinteto: {$vitA} a {$vitB}._\n"
            : '_Quinteto: ' . max($vitA, $vitB) . ' a ' . min($vitA, $vitB)
              . ' pro ' . ($vitA > $vitB ? $nomeA : $nomeB) . "._\n";
    }

    // ── Confronto de verdade: séries de playoff entre os dois ────────────
    $duelo = playoffSeriesEntre($pdo, (int)$a['id'], (int)$b['id']);
    if ($duelo['series']) {
        $txt .= "\n🥊 *Já se enfrentaram no playoff*\n"
              . "*{$duelo['a']} x {$duelo['b']}* em séries\n\n";
        $fases = playoffFases();
        foreach (array_slice($duelo['series'], 0, 6) as $s) {
            $venceu = (int)$s['winner_team_id'] === (int)$a['id'] ? $nomeA : $nomeB;
            $placar = playoffPlacarPorJogos((int)$s['jogos']);
            $txt .= '• T' . (int)$s['season_number'] . ' · ' . ($fases[$s['fase']] ?? $s['fase'])
                  . ': *' . $venceu . '* ' . ($placar ? $placar[0] . '-' . $placar[1] : '') . "\n";
        }
        if (count($duelo['series']) > 6) $txt .= '_+' . (count($duelo['series']) - 6) . " séries antigas_\n";
    }

    /* O bloco "Negócios entre eles" virou UMA LINHA lá em cima, em "Na
       edição atual". A contagem responde a pergunta; a lista de quem foi e
       quem veio era detalhe de outra conversa. */

    if ($h['picks_a_com_b'] || $h['picks_b_com_a']) {
        $txt .= "\n🎯 *Picks de 1ª na mão do outro*\n";
        if ($h['picks_a_com_b']) $txt .= "{$nomeB} tem *{$h['picks_a_com_b']}* pick(s) de 1ª do {$nomeA}\n";
        if ($h['picks_b_com_a']) $txt .= "{$nomeA} tem *{$h['picks_b_com_a']}* pick(s) de 1ª do {$nomeB}\n";
    }

    // O palpite fecha a mensagem. É o motivo de alguém pedir /confronto: o
    // resto é consulta, isto é conversa. Os elencos já vieram pro mano a
    // mano — buscar de novo seriam duas consultas iguais na mesma resposta.
    /* O contexto sai da LIGA, e não destes dois elencos: percentil tirado
       de trinta jogadores diria outra coisa que o /power, e os dois
       comandos precisam dar a mesma força pro mesmo time. */
    $peCtxA = peContextoPorLiga($pdo, (string)($a['league'] ?? ''));
    $peCtxB = peContextoPorLiga($pdo, (string)($b['league'] ?? ''));
    $txt .= wcPalpite($nomeA, $nomeB,
                      wcForcaDoTime($elencoA, $peCtxA),
                      wcForcaDoTime($elencoB, $peCtxB),
                      $duelo, $h);

    return $txt;
}

/**
 * As vagas de tela da próxima live.
 *
 * A venda dura uma hora e é quem chega primeiro: quem está no grupo precisa
 * saber quantas sobraram AGORA, e não depois de abrir o site. Por isso o
 * comando responde as duas coisas que decidem — se está aberta e quantas
 * restam — antes de listar quem já garantiu.
 */
function wcSlotsTela(PDO $pdo, string $termo, ?string $ligaDoGrupo): string
{
    require_once dirname(__DIR__) . '/backend/slots_tela.php';

    $liga = $termo !== '' ? wcNormalizarLiga($termo) : $ligaDoGrupo;
    if (!$liga) return 'De qual liga? Ex.: /slots ELITE';

    $e = slotsTelaEstado($pdo, $liga);
    if (!$e['live']) return "Nenhuma live da temporada regular marcada na {$liga} pras próximas semanas.";

    $hora = slotsTelaHora($e['live']['inicio']);
    $txt  = "📺 *Vagas de tela — {$liga}*\n_Live de {$hora}_\n\n";

    if ($e['motivo'] === 'cedo') {
        $abre = substr((string)$e['abre_em'], 11, 5);
        $txt .= "A venda abre às *{$abre}*, meio-dia do dia da live.\n";
        $txt .= "São {$e['total']} vagas, {$e['preco']} moedas cada — quem chegar primeiro leva.";
        return $txt;
    }
    if ($e['motivo'] === 'comecou') {
        $txt .= "A live já começou — a venda fechou com *{$e['vendidos']}* das {$e['total']} vagas.\n";
    } elseif ($e['restam'] === 0) {
        $txt .= "*ESGOTADO* — as {$e['total']} vagas acabaram.\n";
    } else {
        $txt .= "*ABERTA* — restam *{$e['restam']}* de {$e['total']} vagas, a {$e['preco']} moedas.\n";
    }

    if ($e['lista']) {
        $txt .= "\n*Na tela:*\n";
        foreach ($e['lista'] as $i => $s) {
            $txt .= ($i + 1) . '. ' . trim((string)($s['time_nome'] ?? '')) . "\n";
        }
    }
    if ($e['restam'] > 0 && $e['motivo'] !== 'comecou') {
        $txt .= "\n_Pra garantir a sua, é na loja do site._";
    }
    return rtrim($txt);
}

function wcLendas(PDO $pdo, string $termo, ?string $ligaDoGrupo): string
{
    $liga = $termo !== '' ? wcNormalizarLiga($termo) : $ligaDoGrupo;
    $ovr = wcColunaOvr($pdo);
    $filtro = $liga ? ' AND t.league = ?' : '';
    /* O limite era 25 e cortava em silêncio: a NEXT tem 30 lendas e todas
       empatam em 82 OVR, então cinco times sumiam sem explicação. 33 cobre
       a maior liga; quando o corte acontece, ele fica dito no rodapé. */
    $limite = 'LIMIT 33';

    $st = $pdo->prepare("
        SELECT p.name, p.age, p.position, p.{$ovr} AS ovr, t.city, t.name AS team_name, t.league
        FROM players p JOIN teams t ON t.id = p.team_id
        WHERE COALESCE(p.is_lenda,0) = 1 {$filtro}
        ORDER BY p.{$ovr} DESC, p.name {$limite}
    ");
    $st->execute($liga ? [$liga] : []);
    $lendas = $st->fetchAll(PDO::FETCH_ASSOC);

    if (!$lendas) return 'Nenhuma LENDA marcada' . ($liga ? " na {$liga}" : '') . ' ainda.';

    $txt = '👑 *Lendas' . ($liga ? " — {$liga}" : '') . '* (' . count($lendas) . ")\n\n";
    foreach ($lendas as $l) {
        // Só o apelido do time, sem cidade: "Los Angeles Lakers" vira "Lakers".
        $txt .= "• *{$l['name']}* {$l['ovr']}/{$l['age']}y - {$l['team_name']}"
              . ($liga ? '' : ' _' . $l['league'] . '_') . "\n";
    }
    if (count($lendas) >= 33) {
        $txt .= "\n_Mostrando as 33 primeiras. Peça de uma liga só: /lendas ELITE_";
    }
    return rtrim($txt);
}

/**
 * O Hall da Fama é de GM, não de time — e por isso vinha faltando gente.
 *
 * A consulta daqui filtrava is_active = 1, que na hall_of_fame não quer dizer
 * "registro válido": separa a linha do time atual do GM (com liga e nome de
 * time) das linhas históricas dele (sem liga e sem time, só nome e títulos).
 * Com o filtro, os 24 campeões históricos sumiam — inclusive quem tem mais
 * títulos na FBA inteira. Filtrar por liga junto piorava: linha histórica tem
 * liga nula e nunca casaria.
 *
 * Agora usa getHallOfFameGrouped() de backend/helpers.php, o mesmo que o
 * admin já usa: junta as linhas do mesmo GM e soma os títulos. Uma conta só
 * pra todo o sistema, em vez de duas que discordam.
 *
 * Sem argumento mostra a FBA inteira, mesmo em grupo de liga: título histórico
 * não tem liga, e limitar pela liga do grupo traria de volta o problema exato
 * que este comando estava tendo.
 */
/**
 * Uma linha do Hall: "1. Nome (Time) — 3 títulos".
 */
function wcLinhaHall(int $pos, array $g, int $titulos): string
{
    $nome = trim((string)$g['gm_name']) ?: (string)($g['teams'][0] ?? 'GM sem nome');
    // O time só entra quando o GM ainda está em atividade; nas linhas
    // históricas ele não existe, e inventar um confundiria.
    $time = $g['is_active'] && !empty($g['teams']) ? ' (' . end($g['teams']) . ')' : '';
    return "{$pos}. *{$nome}*{$time} — {$titulos} título" . ($titulos === 1 ? '' : 's') . "\n";
}

/**
 * O Hall de UMA divisão, já ordenado e cortado.
 *
 * Ordena por título, e não pelo weighted_score que vem de getHallOfFameGrouped.
 *
 * O peso serve pro admin, que compara título da ELITE com título da ROOKIE.
 * Aqui ele atrapalha duas vezes: a lista sai fora de ordem pro leitor (10
 * títulos aparecendo antes de 12) e, pior, título histórico tem liga nula,
 * peso 0 — os campeões antigos afundavam pro fim da lista e não entravam no
 * corte. Era o mesmo sumiço, por outro caminho.
 */
function wcHallDaDivisao(array $grupos, string $chave, int $limite): array
{
    $lista = [];
    foreach ($grupos as $g) {
        $n = (int)($g['leagues'][$chave] ?? 0);
        if ($n > 0) $lista[] = [$g, $n];
    }
    usort($lista, fn(array $a, array $b): int =>
        $b[1] <=> $a[1] ?: strcasecmp((string)$a[0]['gm_name'], (string)$b[0]['gm_name']));

    $total = count($lista);
    $txt = '';
    foreach (array_slice($lista, 0, $limite) as $i => [$g, $n]) {
        $txt .= wcLinhaHall($i + 1, $g, $n);
    }
    // Diz quantos ficaram de fora em vez de cortar calado: sem isso a lista
    // parece completa, e quem está no 11º lugar some sem explicação.
    if ($total > $limite) $txt .= '_+' . ($total - $limite) . " fora da lista_\n";
    return [$txt, $total];
}

function wcHall(PDO $pdo, string $termo, ?string $ligaDoGrupo): string
{
    $liga = $termo !== '' ? wcNormalizarLiga($termo) : null;
    if ($termo !== '' && !$liga) return "Liga não reconhecida. Use ELITE, NEXT, RISE ou ROOKIE.";

    // getHallOfFameGrouped lê hof.user_id, coluna que a migração pode não ter
    // criado ainda (ela tem throttle). O admin chama isto antes pelo mesmo
    // motivo — sem a chamada, o comando morre com "Unknown column".
    ensureHallOfFameTable($pdo);
    $grupos = getHallOfFameGrouped($pdo);

    // Uma liga só: a lista dela, mais longa, sem cabeçalho de seção.
    if ($liga) {
        [$corpo] = wcHallDaDivisao($grupos, $liga, 25);
        if ($corpo === '') return "O Hall da Fama da {$liga} está vazio.";
        return rtrim("🏛️ *Hall da Fama — {$liga}*\n\n" . $corpo);
    }

    // Sem argumento: uma seção por divisão, na ordem delas.
    //
    // Era uma lista só, somando os títulos das quatro ligas na mesma linha.
    // Nela um GM com 3 títulos da ROOKIE aparecia à frente de um campeão da
    // ELITE, e não dava pra ler quem manda em cada divisão — que é a pergunta
    // que o grupo faz.
    $secoes = [];
    foreach (WC_DIVISOES as $div) {
        [$corpo] = wcHallDaDivisao($grupos, $div, 10);
        if ($corpo !== '') $secoes[] = "*{$div}*\n" . $corpo;
    }

    // Títulos antigos entraram sem liga (league nulo vira 'N/A' no
    // agrupamento). Sem esta seção eles sumiriam da tela ao dividir por
    // divisão — e são justamente os campeões mais antigos da liga.
    [$hist] = wcHallDaDivisao($grupos, 'N/A', 10);
    if ($hist !== '') $secoes[] = "*Histórico* _(antes das divisões)_\n" . $hist;

    if (!$secoes) return 'O Hall da Fama está vazio.';
    return rtrim("🏛️ *Hall da Fama*\n\n" . implode("\n", $secoes));
}
function wcPremios(PDO $pdo, string $termo, ?string $ligaDoGrupo): string
{
    // O termo pode ser a liga ou um ano ("/premios 2027").
    $ano = preg_match('/^\d{4}$/', trim($termo)) ? (int)trim($termo) : null;
    $liga = $ano ? $ligaDoGrupo : ($termo !== '' ? wcNormalizarLiga($termo) : $ligaDoGrupo);
    if (!$liga) $liga = 'ELITE';

    if (!$ano) {
        $st = $pdo->prepare("SELECT MAX(season_year) FROM awards WHERE league = ?");
        $st->execute([$liga]);
        $ano = (int)($st->fetchColumn() ?: 0);
    }
    if (!$ano) return "A {$liga} ainda não tem prêmios cadastrados.";

    $st = $pdo->prepare("
        SELECT a.award_name, a.player_name, a.points, t.city, t.name AS team_name
        FROM awards a LEFT JOIN teams t ON t.id = a.team_id
        WHERE a.league = ? AND a.season_year = ?
        ORDER BY a.id
    ");
    $st->execute([$liga, $ano]);
    $premios = $st->fetchAll(PDO::FETCH_ASSOC);

    if (!$premios) return "Nada premiado na {$liga} em {$ano}.";

    $txt = "🏆 *Prêmios {$liga} — {$ano}*\n\n";
    foreach ($premios as $p) {
        $quem = $p['player_name'] ?: ($p['team_name'] ? wcNomeDoTime($p) : '—');
        $txt .= '*' . $p['award_name'] . ':* ' . $quem
              . ($p['player_name'] && $p['team_name'] ? ' (' . wcNomeDoTime($p) . ')' : '') . "\n";
    }
    return rtrim($txt);
}

// ─────────────────────────────────────────────────────────────────────────
// Comandos que sabem quem perguntou
// ─────────────────────────────────────────────────────────────────────────

/**
 * /meufantasy — o time do Fantasy FBA de quem digitou, com a escalação.
 *
 * O Fantasy é por PESSOA, não por time da FBA: quem tem time em duas ligas é
 * um cartola só. Por isso aqui basta achar o usuário pelo telefone, sem a
 * pergunta "qual liga?" do wcTimeDeQuemPerguntou.
 */
/** @return array{0:?int, 1:?string} [user_id de quem mandou, erro pra responder] */
function wcFantasyUsuarioDoNumero(PDO $pdo, string $deQuem): array
{
    if (str_contains($deQuem, '@lid')) {
        return [null, "O WhatsApp não está me passando seu número neste grupo, então não sei qual é o seu time. Use */fantasy nome do time*."];
    }
    $digitos = preg_replace('/\D+/', '', explode('@', $deQuem)[0] ?? '');
    if (strlen($digitos) < 8) return [null, "Não consegui identificar seu número por aqui. Use */fantasy nome do time*."];

    $usuarios = array_values(array_unique(array_map(fn($t) => (int)$t['user_id'],
        wcAcharPeloTelefone(wcGmsComTelefone($pdo), $digitos))));
    if (!$usuarios) {
        return [null, "Não achei seu cadastro pelo telefone (o WhatsApp me mandou um número terminado em "
                    . substr($digitos, -4) . "). Use */fantasy nome do time*."];
    }
    return [$usuarios[0], null];
}

function wcMeuFantasy(PDO $pdo, string $deQuem): string
{
    require_once __DIR__ . '/../backend/fantasy.php';
    [$uid, $erro] = wcFantasyUsuarioDoNumero($pdo, $deQuem);
    if (!$uid) return $erro;
    $t = fanTimeParaBot($pdo, $uid, true);
    if (!$t) return "Você ainda não entrou no Fantasy FBA. Monte seu time: https://fbabrasil.com.br/fantasy.php";
    return wcFantasyTexto($t, true);
}

/**
 * /fantasy nome do time — o time de outro cartola.
 * Com o mercado aberto a escalação fica escondida (só diz se já escalou).
 */
function wcFantasy(PDO $pdo, string $arg, string $deQuem): string
{
    require_once __DIR__ . '/../backend/fantasy.php';
    if ($arg === '') {
        return $deQuem !== '' ? wcMeuFantasy($pdo, $deQuem) : "Use assim: /fantasy nome do time";
    }
    $achados = fanBuscarCartolas($pdo, $arg);
    if (!$achados) return "Não achei nenhum time do Fantasy com \"{$arg}\".";
    if (count($achados) > 1) {
        $lista = array_slice($achados, 0, 6);
        return "Achei " . count($achados) . " times com \"{$arg}\":\n"
             . implode("\n", array_map(fn($a) => "• {$a['time']} ({$a['gm']})", $lista))
             . "\n\nManda o nome inteiro, tipo: /fantasy {$lista[0]['time']}";
    }
    // Buscou o próprio time pelo nome: é dele, então mostra mesmo com o mercado aberto.
    $euMesmo = $deQuem !== '' && wcFantasyUsuarioDoNumero($pdo, $deQuem)[0] === $achados[0]['user_id'];
    $t = fanTimeParaBot($pdo, $achados[0]['user_id'], $euMesmo);
    return $t ? wcFantasyTexto($t, $euMesmo) : "Não achei esse time.";
}

/**
 * /temporada [número] [liga] — o resumo de uma temporada da edição atual:
 * campeão, vice, MVP das Finais, seed 1 de cada conferência, os prêmios e a
 * pick 1 do draft daquela temporada.
 *
 * A ordem dos argumentos é livre ("/temporada 1 elite" ou "/temporada elite
 * 1"). Sem liga, a do grupo, e sem grupo de liga, a ELITE. Sem número, a
 * última temporada que já tem campeão.
 *
 * A temporada é a da SPRINT ATIVA — "temporada 1" é a T1 de agora, não a de
 * um ciclo antigo. Só sem edição ativa cai na mais recente com esse número.
 */
function wcTemporadaResumo(PDO $pdo, string $arg, ?string $ligaDoGrupo): string
{
    $numero = null; $liga = null;
    foreach (preg_split('/\s+/', trim($arg)) as $p) {
        if ($p === '') continue;
        if (preg_match('/^t?(\d{1,2})$/i', $p, $m)) { $numero = (int)$m[1]; continue; }
        $l = wcNormalizarLiga($p);
        if (!$l) return "Não entendi \"{$p}\". Use assim: /temporada 1 ou /temporada 1 elite";
        $liga = $l;
    }
    $liga ??= $ligaDoGrupo ? (wcNormalizarLiga($ligaDoGrupo) ?? 'ELITE') : 'ELITE';

    $comSprint = "SELECT s.id, s.season_number, s.year, s.status FROM seasons s JOIN sprints sp ON sp.id = s.sprint_id
                   WHERE s.league = ? AND sp.status = 'active'";
    if ($numero === null) {
        // Sem número: a última com campeão registrado.
        $st = $pdo->prepare($comSprint . " AND EXISTS (SELECT 1 FROM playoff_results pr WHERE pr.season_id = s.id AND pr.position = 'champion')
                                           ORDER BY s.season_number DESC, s.id DESC LIMIT 1");
        $st->execute([$liga]);
    } else {
        $st = $pdo->prepare($comSprint . " AND s.season_number = ? ORDER BY s.id DESC LIMIT 1");
        $st->execute([$liga, $numero]);
    }
    $s = $st->fetch(PDO::FETCH_ASSOC);
    // Com sprint ativa, número que ela não tem é número que não existe: a T9 de
    // um ciclo antigo não é resposta pra "temporada 9" hoje.
    $stSprint = $pdo->prepare("SELECT COUNT(*) FROM sprints WHERE league = ? AND status = 'active'");
    $stSprint->execute([$liga]);
    if (!$s && $numero !== null && (int)$stSprint->fetchColumn() > 0) {
        return "A {$liga} ainda não chegou na temporada {$numero} nesta edição.";
    }
    if (!$s && $numero !== null) {
        $st = $pdo->prepare("SELECT id, season_number, year, status FROM seasons WHERE league = ? AND season_number = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$liga, $numero]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
    }
    if (!$s) {
        return $numero === null ? "A {$liga} ainda não tem temporada com campeão nesta edição."
                                : "A {$liga} não tem a temporada {$numero}.";
    }
    $sid = (int)$s['id'];

    $nome = function (?int $teamId) use ($pdo): string {
        static $cache = [];
        if (!$teamId) return '—';
        if (!isset($cache[$teamId])) {
            $st = $pdo->prepare("SELECT name FROM teams WHERE id = ?");
            $st->execute([$teamId]);
            $cache[$teamId] = (string)($st->fetchColumn() ?: '?');
        }
        return $cache[$teamId];
    };

    $st = $pdo->prepare("SELECT position, team_id FROM playoff_results WHERE season_id = ? AND position IN ('champion', 'runner_up')");
    $st->execute([$sid]);
    $po = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $po[$r['position']] = (int)$r['team_id'];

    $st = $pdo->prepare("SELECT award_type, team_id, player_name FROM season_awards WHERE season_id = ?");
    $st->execute([$sid]);
    $premio = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) $premio[$a['award_type']] ??= $a;
    $txtPremio = fn(string $tipo) => isset($premio[$tipo])
        ? $premio[$tipo]['player_name'] . ' (' . $nome((int)$premio[$tipo]['team_id']) . ')' : '—';

    $st = $pdo->prepare("SELECT UPPER(COALESCE(ss.conference, t.conference)) conf, ss.team_id
                           FROM season_standings ss JOIN teams t ON t.id = ss.team_id
                          WHERE ss.season_id = ? AND ss.position = 1");
    $st->execute([$sid]);
    $seed = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $seed[$r['conf']] = (int)$r['team_id'];

    // A pick 1 do draft DESTA temporada (o que acontece no fim dela).
    $st = $pdo->prepare("SELECT ds.id AS sessao, o.team_id, o.original_team_id, dp.name jogador
                           FROM draft_sessions ds
                           JOIN draft_order o ON o.draft_session_id = ds.id AND o.round = 1 AND o.pick_position = 1
                      LEFT JOIN draft_pool dp ON dp.id = o.picked_player_id
                          WHERE ds.season_id = ? ORDER BY ds.id DESC LIMIT 1");
    $st->execute([$sid]);
    $pick = $st->fetch(PDO::FETCH_ASSOC);
    /* Loteria em andamento: a pick 1 é o clímax da cerimônia, e o /temporada
       não pode entregá-la antes do anúncio. */
    if ($pick) {
        require_once __DIR__ . '/../backend/draft_swaps.php';
        if (isset(draftPosicoesNaUrna($pdo, (int)$pick['sessao'])[1])) $pick = null;
    }
    if (!$pick) {
        $txtPick = 'ainda não definida';
    } else {
        $via = ((int)$pick['original_team_id'] && (int)$pick['original_team_id'] !== (int)$pick['team_id'])
            ? ' via ' . $nome((int)$pick['original_team_id']) : '';
        $txtPick = ($pick['jogador'] ? $pick['jogador'] . ' — ' : 'ainda não escolhida — ') . $nome((int)$pick['team_id']) . $via;
    }

    $l = ["📅 *Temporada {$s['season_number']} — {$liga}*" . ($s['year'] ? " ({$s['year']})" : ''), ''];
    if (!$po && !$seed && !$premio) $l[] = '_Temporada ainda sem resultado lançado._';
    $l[] = '🏆 *Campeão:* ' . $nome($po['champion'] ?? null);
    $l[] = '🥈 *Vice:* ' . $nome($po['runner_up'] ?? null);
    // O MVP das Finais só é registrado na ELITE: nas outras a linha seria sempre "—".
    if ($liga === 'ELITE' || isset($premio['finals_mvp'])) $l[] = '⭐ *MVP das Finais:* ' . $txtPremio('finals_mvp');
    $l[] = '';
    $l[] = '🔴 *Seed 1 Oeste:* ' . $nome($seed['OESTE'] ?? null);
    $l[] = '🔵 *Seed 1 Leste:* ' . $nome($seed['LESTE'] ?? null);
    $l[] = '';
    $l[] = '🏅 *MVP:* ' . $txtPremio('mvp');
    $l[] = '🌱 *ROY:* ' . $txtPremio('roy');
    $l[] = '🛡️ *DPOY:* ' . $txtPremio('dpoy');
    $l[] = '📈 *MIP:* ' . $txtPremio('mip');
    $l[] = '🪑 *6º Homem:* ' . $txtPremio('6th_man');
    $l[] = '';
    $l[] = '🎯 *Pick 1:* ' . $txtPick;
    return implode("\n", $l);
}

/**
 * /fantasyescalados — os 10 jogadores mais escalados na rodada de agora.
 *
 * Conta em quantos times o jogador está (titular ou 6º homem). Com o mercado aberto a lista é parcial e diz isso; ela não abre a
 * escalação de ninguém, só o agregado.
 */
function wcFantasyEscalados(PDO $pdo): string
{
    require_once __DIR__ . '/../backend/fantasy.php';
    $r = fanRodadaAtual($pdo);
    if (!$r) return "O Fantasy FBA ainda não tem rodada aberta.";
    $st = $pdo->prepare("SELECT pg, sg, sf, pf, c, reserva FROM fantasy_escalacoes WHERE rodada_id = ?");
    $st->execute([(int)$r['id']]);
    $times = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$times) return "Ninguém escalou na rodada T{$r['season_number']} ainda.";

    $vezes = [];
    foreach ($times as $e) {
        foreach (['pg', 'sg', 'sf', 'pf', 'c', 'reserva'] as $k) {
            $pid = (int)($e[$k] ?? 0);
            if ($pid > 0) $vezes[$pid] = ($vezes[$pid] ?? 0) + 1;
        }
    }
    arsort($vezes);
    $top = array_slice($vezes, 0, 10, true);
    $nomes = wcNomesDosJogadores($pdo, array_keys($top));

    $status = $r['status'] === 'aberta' ? ' · mercado aberto, parcial' : '';
    $txt = "⭐ *Fantasy FBA — mais escalados*\nRodada T{$r['season_number']} · " . count($times) . " time" . (count($times) === 1 ? '' : 's') . "{$status}\n\n";
    $i = 1;
    foreach ($top as $pid => $n) {
        $j = $nomes[$pid] ?? ['nome' => "Jogador #{$pid}", 'time' => ''];
        $txt .= "{$i}. *{$j['nome']}*" . ($j['time'] ? " ({$j['time']})" : '') . " — {$n} " . ($n === 1 ? 'time' : 'times') . "\n";
        $i++;
    }
    return rtrim($txt);
}

/**
 * /fantasypontos — os 10 jogadores que mais pontuaram na rodada.
 *
 * A pontuação é a mesma do app (média por jogo × presença + bônus). Com o
 * mercado aberto a temporada ainda não tem jogo, então cai na rodada anterior.
 */
function wcFantasyPontos(PDO $pdo, int $top = 10, ?array $rodada = null): string
{
    require_once __DIR__ . '/../backend/fantasy.php';
    $r = $rodada ?? fanRodadaAtual($pdo);
    if (!$r) return "O Fantasy FBA ainda não tem rodada aberta.";
    $pontos = fanPontosDaTemporada($pdo, (int)$r['season_id'])['id'];
    if (!$pontos && $r['status'] === 'aberta') {
        $st = $pdo->prepare("SELECT * FROM fantasy_rodadas WHERE id < ? ORDER BY id DESC LIMIT 1");
        $st->execute([(int)$r['id']]);
        $ant = $st->fetch(PDO::FETCH_ASSOC);
        if ($ant) { $r = $ant; $pontos = fanPontosDaTemporada($pdo, (int)$r['season_id'])['id']; }
    }
    if (!$pontos) return "A rodada T{$r['season_number']} ainda não tem pontuação — os pontos aparecem quando a temporada tiver jogos lançados.";

    uasort($pontos, fn($a, $b) => $b['total'] <=> $a['total']);
    $melhores = array_slice($pontos, 0, $top, true);

    /* OS 5 PIORES SAEM DOS ESCALADOS. Entre todos os jogadores, os piores
       são quem mal entrou em quadra e fez 0 — lista que não diz nada a
       ninguém. O que interessa ao cartola é quem ele escalou e não rendeu. */
    $escalados = [];
    $st = $pdo->prepare("SELECT pg, sg, sf, pf, c, reserva FROM fantasy_escalacoes WHERE rodada_id = ?");
    $st->execute([(int)$r['id']]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) foreach ($e as $pid) if ((int)$pid > 0) $escalados[(int)$pid] = true;
    $piores = array_diff_key(array_intersect_key($pontos, $escalados), $melhores);
    uasort($piores, fn($a, $b) => $a['total'] <=> $b['total']);
    $piores = array_slice($piores, 0, 5, true);

    $nomes = wcNomesDosJogadores($pdo, array_merge(array_keys($melhores), array_keys($piores)));
    $f = fn($n) => number_format((float)$n, 1, ',', '.');
    // Só o nome e os pontos (pedido da liga, 17/09/2026): jogos e bônus
    // faziam cada linha quebrar em duas no celular.
    $linha = function (int $i, int $pid, array $d) use ($nomes, $f): string {
        $j = $nomes[$pid] ?? ['nome' => "Jogador #{$pid}", 'time' => ''];
        return "{$i}. *{$j['nome']}*" . ($j['time'] ? " ({$j['time']})" : '') . " — " . $f($d['total']) . " pts\n";
    };
    $status = $r['status'] === 'fechada' ? ' · parcial' : '';
    $txt = "🏆 *Fantasy FBA — jogadores da rodada*\nRodada T{$r['season_number']}{$status}\n\n*🔝 Top {$top}*\n";
    $i = 1;
    foreach ($melhores as $pid => $d) $txt .= $linha($i++, (int)$pid, $d);
    if ($piores) {
        $txt .= "\n*🔻 Piores escalados*\n";
        $i = 1;
        foreach ($piores as $pid => $d) $txt .= $linha($i++, (int)$pid, $d);
    }
    return rtrim($txt);
}

/**
 * A rodada do Fantasy que tem pontos pra mostrar: a atual, ou a anterior
 * quando o mercado da atual ainda está aberto (não houve jogo). Mesma regra
 * do /fantasypontos.
 */
function wcFantasyRodadaComPontos(PDO $pdo): ?array
{
    require_once __DIR__ . '/../backend/fantasy.php';
    $r = fanRodadaAtual($pdo);
    if ($r && $r['status'] === 'aberta') {
        $st = $pdo->prepare("SELECT * FROM fantasy_rodadas WHERE id < ? ORDER BY id DESC LIMIT 1");
        $st->execute([(int)$r['id']]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: $r;
    }
    return $r ?: null;
}

/** Uma linha de time do Fantasy: posição, time, primeiro nome do GM e pontos. */
function wcFantasyLinhaTime(int $pos, array $t, bool $nomeRepetido = false): string
{
    $gm = trim((string)($t['gm'] ?? ''));
    $primeiro = explode(' ', $gm)[0];
    // "Time do Ramon (Ramon)" repetiria o nome: o GM só entra quando o time
    // tem nome próprio — ou, com o nome COMPLETO, quando dois times aparecem
    // iguais na lista (dois "Time do Vinicius").
    if ($nomeRepetido && $gm !== '')                                  $sufixo = " ({$gm})";
    elseif ($primeiro !== '' && !str_contains((string)$t['time'], $primeiro)) $sufixo = " ({$primeiro})";
    else                                                              $sufixo = '';
    return "{$pos}. *{$t['time']}*{$sufixo} — " . number_format((float)$t['pontos'], 1, ',', '.') . " pts\n";
}

/** Os nomes de time que aparecem mais de uma vez na lista. */
function wcFantasyNomesRepetidos(array $lista): array
{
    $n = [];
    foreach ($lista as $t) $n[(string)$t['time']] = ($n[(string)$t['time']] ?? 0) + 1;
    return array_filter($n, fn($c) => $c > 1);
}

/**
 * /fantasyrodada — os times que mais e menos pontuaram na rodada: top 8 e os
 * 5 últimos. Pontos do app (fanRanking); rodada fechada sai como parcial.
 */
function wcFantasyRodada(PDO $pdo, ?array $rodada = null): string
{
    require_once __DIR__ . '/../backend/fantasy.php';
    $r = $rodada ?? wcFantasyRodadaComPontos($pdo);
    if (!$r) return "O Fantasy FBA ainda não tem rodada aberta.";
    if ($r['status'] === 'aberta') return "A rodada T{$r['season_number']} está com o mercado aberto — ainda não tem pontos.";

    $lista = array_values(array_filter(fanRanking($pdo, $r)['rodada'], fn($t) => $t['pontos'] !== null));
    if (!$lista) return "Ninguém pontuou na rodada T{$r['season_number']} ainda.";

    $status = $r['status'] === 'fechada' ? ' · parcial' : '';
    $txt = "🏀 *Fantasy FBA — times da rodada*\nRodada T{$r['season_number']}{$status} · " . count($lista) . " times\n\n*🔝 Top 8*\n";
    $rep = wcFantasyNomesRepetidos($lista);
    foreach (array_slice($lista, 0, 8) as $i => $t) $txt .= wcFantasyLinhaTime($i + 1, $t, isset($rep[$t['time']]));

    // Os 5 de baixo não repetem ninguém do top 8, mesmo com poucos times.
    $total = count($lista);
    $inicioFundo = max(8, $total - 5);
    if ($inicioFundo < $total) {
        $txt .= "\n*🔻 Menos pontos*\n";
        foreach (array_slice($lista, $inicioFundo, null, true) as $i => $t) $txt .= wcFantasyLinhaTime($i + 1, $t, isset($rep[$t['time']]));
    }
    return rtrim($txt);
}

/**
 * /fantasyliga [liga] — a tabela acumulada do Fantasy. Com liga (ELITE, NEXT,
 * RISE, ROOKIE), só os cartolas com time nela, como a aba por liga do app;
 * sem liga, a geral.
 */
function wcFantasyLiga(PDO $pdo, string $termo): string
{
    require_once __DIR__ . '/../backend/fantasy.php';
    $termo = trim($termo);
    $liga = $termo !== '' ? wcNormalizarLiga($termo) : null;
    if ($termo !== '' && !$liga) return "Liga não reconhecida. Use /fantasyliga ELITE, NEXT, RISE ou ROOKIE — ou só /fantasyliga pra geral.";

    $r = wcFantasyRodadaComPontos($pdo);
    if (!$r) return "O Fantasy FBA ainda não tem rodada aberta.";
    $rk = fanRanking($pdo, $r);
    $lista = $liga ? ($rk['por_liga'][$liga] ?? []) : $rk['geral'];
    if (!$lista) {
        return $liga ? "Nenhum cartola da {$liga} pontuou no Fantasy ainda." : "Ninguém pontuou no Fantasy ainda.";
    }

    $txt = "📊 *Fantasy FBA — " . ($liga ? "tabela da {$liga}" : 'tabela geral') . "*\n"
         . count($lista) . " times · pontos somados das rodadas encerradas\n\n";
    $rep = wcFantasyNomesRepetidos($lista);
    foreach ($lista as $i => $t) $txt .= wcFantasyLinhaTime($i + 1, $t, isset($rep[$t['time']]));
    if (!$liga) $txt .= "\n_Por liga: /fantasyliga next_";
    return rtrim($txt);
}

/** [id => ['nome' => ..., 'time' => nome do time sem cidade]] pra listas do Fantasy. */
function wcNomesDosJogadores(PDO $pdo, array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return [];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT p.id, p.name, t.name AS time FROM players p LEFT JOIN teams t ON t.id = p.team_id WHERE p.id IN ($ph)");
    $st->execute($ids);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) $out[(int)$l['id']] = ['nome' => $l['name'], 'time' => (string)($l['time'] ?? '')];
    return $out;
}

/**
 * /cap+ — quem está dando Cap Flex na ELITE, time por time (só o nome do
 * time) e quanto cada jogador soma. Mesmo cálculo da tela Folha & Cap.
 */
function wcCapMais(PDO $pdo): string
{
    $st = $pdo->prepare("SELECT id, name FROM teams WHERE league = ? ORDER BY name");
    $st->execute(['ELITE']);
    $com = []; $sem = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $s = getTeamCapSummary($pdo, (int)$t['id']);
        $quem = [];
        foreach ($s['roster'] as $r) {
            if (!empty($r['cap_flex_counted'])) {
                $quem[] = $r['name'] . (!empty($r['is_lenda']) ? ' (lenda)' : '') . " +{$r['cap_flex_value']}M";
            }
        }
        if ($quem) $com[] = ['time' => $t['name'], 'total' => (int)$s['cap_flex_total'], 'teto' => (int)$s['cap_max'], 'quem' => $quem];
        else $sem[] = $t['name'];
    }
    usort($com, fn($a, $b) => $b['total'] <=> $a['total'] ?: strcmp($a['time'], $b['time']));
    $txt = "⚡ *Cap Flex — ELITE*\n_jogador escolhido pelo time no draft anual (draft inicial não conta) ou lenda nunca trocada: 85–89 +3M · 90–92 +5M · 93+ +8M, até 2 por time_\n\n";
    foreach ($com as $c) {
        $txt .= "*{$c['time']}* +{$c['total']}M (teto {$c['teto']}M): " . implode(', ', $c['quem']) . "\n";
    }
    if ($sem) $txt .= "\n_Sem Cap Flex:_ " . implode(', ', $sem);
    return rtrim($txt);
}

function wcFantasyTexto(array $t, bool $meu): string
{
    $f = fn($n) => number_format((float)$n, 1, ',', '.');
    $l = ["⭐ *Fantasy FBA — {$t['time']}*", "{$t['gm']} · patrimônio F\$ " . $f($t['patrimonio'])];
    $r = $t['rodada'];
    if (!$r) {
        $l[] = '';
        $l[] = '_Nenhuma rodada aberta ainda._';
        return implode("\n", $l);
    }
    $status = ['aberta' => 'mercado aberto', 'fechada' => 'em andamento', 'encerrada' => 'encerrada'][$r['status']] ?? $r['status'];
    $l[] = "Rodada T{$r['temporada']} · {$status}";
    $l[] = '';

    if (!$t['escalou']) {
        $l[] = $meu
            ? ($r['status'] === 'aberta' ? "Você ainda não salvou a escalação desta rodada.\n👉 https://fbabrasil.com.br/fantasy.php" : 'Você não escalou nesta rodada.')
            : 'Não escalou nesta rodada.';
    } elseif ($t['escondida']) {
        $l[] = '✅ Já escalou. O time aparece quando o mercado fechar.';
    } else {
        foreach ($t['jogadores'] as $j) {
            $valor = $j['pontos'] !== null ? $f($j['pontos']) . ' pts' : ($j['preco'] !== null ? 'F$ ' . $f($j['preco']) : '');
            $nota = $j['saiu'] ? ' _saiu pro 6º_' : ($j['entrou'] ? ' _entrou_' : ($j['banco'] ? ' _ficou no banco_' : ''));
            $nome = $j['saiu'] ? "~{$j['nome']}~" : $j['nome'];
            $l[] = "*{$j['pos']}* {$nome}" . ($j['capitao'] ? ' (C)' : '') . " — {$valor}{$nota}";
        }
        $l[] = '';
        if ($t['total'] !== null) {
            $l[] = '*Total: ' . $f($t['total']) . ' pts*' . ($r['status'] === 'fechada' ? ' _(parcial)_' : '')
                 . ($t['colocacao'] ? ' · ' . $t['colocacao'] . 'º' . ($t['participantes'] ? ' de ' . $t['participantes'] : '') : '');
        } else {
            $l[] = 'Custo F$ ' . $f($t['custo']);
        }
    }

    $u = $t['ultima'];
    if ($u && !($r['status'] === 'encerrada' && $u['temporada'] === $r['temporada'])) {
        $l[] = '';
        $l[] = "Última rodada (T{$u['temporada']}): " . $f($u['pontos']) . " pts · {$u['colocacao']}º"
             . ($u['moedas'] ? " · +{$u['moedas']} FBA Points" : '');
    }
    return implode("\n", $l);
}


// ─────────────────────────────────────────────────────────────────────────

/**
 * Roteia o texto pro comando. Retorna null quando não é comando conhecido —
 * o webhook trata null como "não responder".
 *
 * $ligaDoGrupo é a liga do grupo de onde veio a mensagem, quando ele é de uma
 * liga só. Serve pros comandos que dá pra responder sem argumento.
 */
/**
 * Só o nome do comando: "/cap lakers" vira "cap".
 *
 * Existe pra que o webhook possa GRAVAR qual comando foi pedido sem repetir a
 * regra de separação — ela já esteve escrita em dois lugares neste projeto, e
 * regra repetida é regra que diverge no dia em que uma das duas muda.
 */
function wcNomeDoComando(string $texto): string
{
    $texto = trim($texto);
    if ($texto === '' || $texto[0] !== '/') return '';
    $partes = preg_split('/\s+/', substr($texto, 1), 2);
    return mb_strtolower($partes[0] ?? '');
}

/**
 * Comandos que falam de negócio fechado ou em andamento — leilão, oferta,
 * decisão de proposta. Neles o jogador aparece SEMPRE pelo nome real: é o nome
 * que identifica quem vai pra onde, e o apelido ali só confundiria.
 */
const WC_SEM_APELIDO = ['aceitar', 'recusar', 'jogosemana', 'jogodasemana', 'leilao', 'oferta', 'lance', 'lances'];

/**
 * "SUBSTITUIR NOME" (players.player_tag_copy): no WhatsApp o jogador aparece
 * pelo texto da tag. É só estético — no app nada muda, e a busca continua pelo
 * nome real (/jogador LeBron James acha e responde "King James").
 *
 * A troca é feita no texto pronto, depois do comando, pra valer em qualquer
 * resposta sem mexer em cada consulta. Pra não trocar o jogador errado:
 * - só olha a liga do grupo, quando o grupo é de uma liga;
 * - nome repetido nesse escopo (homônimo) fica de fora — não dá pra saber de
 *   qual dos dois o texto está falando.
 */
function wcAplicarApelidos(PDO $pdo, string $texto, ?string $liga, bool $recarregar = false): string
{
    if ($texto === '') return $texto;
    static $cache = [];
    $chave = strtoupper((string)$liga);
    if ($recarregar || !isset($cache[$chave])) {
        $filtroLiga = $chave !== '' ? ' AND t.league = ?' : '';
        $params = $chave !== '' ? [$chave] : [];
        $st = $pdo->prepare("SELECT TRIM(p.name) AS nome, TRIM(p.player_tag) AS tag
                               FROM players p JOIN teams t ON t.id = p.team_id
                              WHERE p.player_tag_copy = 1 AND p.player_tag IS NOT NULL AND TRIM(p.player_tag) <> ''{$filtroLiga}");
        $st->execute($params);
        $mapa = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['nome'] === '' || mb_strtolower($r['nome']) === mb_strtolower($r['tag'])) continue;
            $mapa[$r['nome']] = $r['tag'];
        }
        if ($mapa) {
            $ph = implode(',', array_fill(0, count($mapa), '?'));
            $st = $pdo->prepare("SELECT TRIM(p.name) AS nome, COUNT(*) AS n FROM players p JOIN teams t ON t.id = p.team_id
                                  WHERE TRIM(p.name) IN ($ph){$filtroLiga} GROUP BY TRIM(p.name) HAVING COUNT(*) > 1");
            $st->execute(array_merge(array_keys($mapa), $params));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) unset($mapa[$r['nome']]);
        }
        // Nome mais longo primeiro: "Gary Payton II" antes de "Gary Payton".
        uksort($mapa, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $cache[$chave] = $mapa;
    }
    foreach ($cache[$chave] as $nome => $tag) {
        $texto = preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($nome, '/') . '(?![\p{L}\p{N}])/iu', addcslashes($tag, '\\$'), $texto);
    }
    return $texto;
}

function wcResponderComando(PDO $pdo, string $texto, ?string $ligaDoGrupo = null,
                            string $deQuem = '', string $grupoJid = '',
                            string $gatilho = 'comando', ?array $midia = null): ?string
{
    $resposta = wcResponderComandoCru($pdo, $texto, $ligaDoGrupo, $deQuem, $grupoJid, $gatilho, $midia);
    if ($resposta === null || $resposta === '') return $resposta;

    /* O COMANDO PODE TER DEMORADO. O /duvida fala com o modelo lá fora e volta
       meio minuto depois; o banco desta hospedagem já derrubou a conexão nesse
       tempo, e daqui pra frente tudo que toca o banco morre — os apelidos aqui
       embaixo, e o INSERT na fila lá no webhook. Reabrir aqui é o ponto em que
       a resposta ainda está inteira na mão. */
    require_once __DIR__ . '/../backend/db.php';
    $pdo = dbRevive($pdo);
    if (in_array(wcNomeDoComando($texto), WC_SEM_APELIDO, true)) return $resposta;
    try {
        return wcAplicarApelidos($pdo, $resposta, $ligaDoGrupo);
    } catch (Throwable $e) {
        // Apelido é enfeite: se der erro, vai o nome real.
        error_log('[whatsapp-cmd] apelidos: ' . $e->getMessage());
        return $resposta;
    }
}

function wcResponderComandoCru(PDO $pdo, string $texto, ?string $ligaDoGrupo = null,
                               string $deQuem = '', string $grupoJid = '',
                               string $gatilho = 'comando', ?array $midia = null): ?string
{
    $texto = trim($texto);
    if ($texto === '' || $texto[0] !== '/') return null;

    // Separa "/cap lakers" em "cap" e "lakers".
    $partes = preg_split('/\s+/', substr($texto, 1), 2);
    $cmd = mb_strtolower($partes[0] ?? '');
    $arg = trim($partes[1] ?? '');

    // O WhatsApp deixa mencionar o bot; tirar o @ evita comando engolido.
    $arg = trim(preg_replace('/@\d+/', '', $arg));

    try {
        // Voto do quiz: /1 a /4. Vem antes do switch porque o comando é o
        // próprio número, e devolve string VAZIA — atendido sem resposta.
        //
        // O silêncio não é economia de texto: são doze pessoas votando contra
        // um freio de doze comandos por minuto. Se cada voto tivesse resposta,
        // o quiz derrubaria o bot no meio da própria rodada.
        if (preg_match('/^[1-4]$/', $cmd) && $grupoJid !== '' && $deQuem !== '') {
            require_once __DIR__ . '/../backend/quiz.php';
            quizVotar($pdo, $grupoJid, $deQuem, (int)$cmd);
            return '';
        }

        switch ($cmd) {
            case 'ajuda':
            case 'comandos':
            case 'help':
                return wcAjuda();

            // As estatísticas da liga. O catálogo mora em
            // backend/estatisticas_bot.php, e é ele que diz quais comandos
            // existem — não uma segunda lista aqui.
            case 'estatisticas':
            case 'estatísticas':
            case 'stats':
                require_once __DIR__ . '/../backend/estatisticas_bot.php';
                return ebListar($ligaDoGrupo);

            case 'apostas':
            case 'aposta':
            case 'palpites':
                require_once __DIR__ . '/../backend/apostas.php';
                return apostasTextoParcial($pdo);

            /* ── O CLUBE FBA ──────────────────────────────────────────
               O catálogo mora em backend/clube_bot.php. Ele fica fora
               deste arquivo porque o Clube vai ganhar módulos (livros,
               filmes, música) e cada um traz um punhado de comandos —
               juntos aqui virariam mais mil linhas no meio da liga de
               basquete, que não tem nada a ver com eles. */
            /* AINDA DESLIGADOS. Com TB_LIGADO em false os dois devolvem null,
               que neste roteador quer dizer "não é comando meu" — o bot fica
               calado e nada denuncia que eles existem. A liga ainda vai
               decidir se quer. @see backend/tatica_bot.php */
            case 'tatica':
            case 'tática':
                require_once __DIR__ . '/../backend/tatica_bot.php';
                if (!tbLigado()) return null;
                if ($arg === '') return 'Use assim: /tatica coyotes';
                [$tT, $erroT] = wcResolverTime($pdo, $arg, $ligaDoGrupo);
                if ($erroT) return $erroT;
                return tbResponder($pdo, $tT);

            case 'minhatatica':
            case 'minhatática':
                require_once __DIR__ . '/../backend/tatica_bot.php';
                if (!tbLigado()) return null;
                [$tM, $erroM] = wcTimeDeQuemPerguntou($pdo, $deQuem, $ligaDoGrupo);
                if (!$tM) return $erroM;
                return tbResponder($pdo, $tM);

            case 'clube':
            case 'clubefba':
                require_once __DIR__ . '/../backend/clube_bot.php';
                return cbMenu();

            case 'topseries':
            case 'topserie':
            case 'topséries':
            case 'melhoresseries':
                require_once __DIR__ . '/../backend/clube_bot.php';
                return cbTopSeries($pdo);

            case 'seriesmomento':
            case 'sériesmomento':
            case 'seriemomento':
                require_once __DIR__ . '/../backend/clube_bot.php';
                return cbSeriesMomento($pdo);

            case 'seriesfila':
            case 'filaseries':
            case 'queroverseries':
                require_once __DIR__ . '/../backend/clube_bot.php';
                return cbSeriesFila($pdo);

            /* As variações são as que ele escreveu e as que a mão erra:
               singular, plural e com acento. Comando que não responde
               por causa de um "s" vira "o bot tá quebrado" no grupo. */
            case 'minhasseries':
            case 'minhasserie':
            case 'minhaserie':
            case 'minhasséries':
            case 'meusclube':
            case 'meuclube': {
                require_once __DIR__ . '/../backend/clube_bot.php';
                [$u, $erroU] = wcUsuarioDeQuemPerguntou($pdo, $deQuem);
                if (!$u) return $erroU;
                return cbMinhasSeries($pdo, (int)$u['id'], (string)$u['name']);
            }

            case 'seriesde':
            case 'sériesde':
            case 'seriegm':
            case 'seriesgm':
                require_once __DIR__ . '/../backend/clube_bot.php';
                return cbSeriesDe($pdo, $arg);

            case 'serie':
            case 'série':
                require_once __DIR__ . '/../backend/clube_bot.php';
                return cbSerie($pdo, $arg);

            case 'jogador':
            case 'player':
                return wcJogador($pdo, $arg, $ligaDoGrupo);

            case 'historico':
            case 'histórico':
            case 'carreira':
                return wcHistorico($pdo, $arg, $ligaDoGrupo);

            case 'time':
            case 'elenco':
                return wcTime($pdo, $arg, null, $ligaDoGrupo);

            case 'cap':
            case 'folha':
                return wcCap($pdo, $arg, null, $ligaDoGrupo);

            case 'cap+':
            case 'capflex':
            case 'capmais':
                return wcCapMais($pdo);

            case 'fantasyescalados':
            case 'escalados':
                return wcFantasyEscalados($pdo);

            case 'fantasypontos':
            case 'fantasypontuacao':
            case 'fantasypontuação':
                return wcFantasyPontos($pdo);

            case 'fantasyrodada':
                return wcFantasyRodada($pdo);

            case 'temporada':
            case 'season':
                return wcTemporadaResumo($pdo, $arg, $ligaDoGrupo);

            case 'fantasyliga':
            case 'fantasytabela':
                return wcFantasyLiga($pdo, $arg);

            case 'picks':
            case 'pick':
                return wcPicks($pdo, $arg, null, $ligaDoGrupo);

            // Duas perguntas diferentes, dois comandos: /ranking é a corrida
            // do ciclo em pontos; /tabela é a classificação da temporada.
            case 'ranking':
            case 'pontos':
                return wcRankingPontos($pdo, $arg, $ligaDoGrupo);

            // A sprint é outra janela que o ciclo do /ranking: é o bloco de 3
            // temporadas que vale R$ 40 e a subida na ROOKIE.
            case 'rankingsprint':
            case 'sprint':
            case 'sprints':
                return wcRankingSprint($pdo, $arg, $ligaDoGrupo);

            case 'classificacao':
            case 'classificação':
            case 'tabela':
                return wcClassificacao($pdo, $arg, $ligaDoGrupo);

            case 'playoffs':
            case 'playoff':
            case 'offs':
            case 'chaveamento':
                return wcPlayoffs($pdo, $arg, $ligaDoGrupo);

            case 'power':
            case 'powerranking':
                return wcPowerRanking($pdo, $arg, $ligaDoGrupo);

            case 'powerc':
            case 'powerconf':
            case 'powerconferencia':
                return wcPowerRankingConferencia($pdo, $arg, $ligaDoGrupo);

            case 'divisoes':
            case 'divisões':
            case 'divisao':
            case 'divisão':
                return wcDivisoes($pdo, $arg, $ligaDoGrupo);

            case 'atualizados':
            case 'atualizacao':
            case 'atualização':
            case 'naoatualizaram':
                return wcAtualizados($pdo, $arg, $ligaDoGrupo);

            // O analista da liga: título, subir e cair, com a simulação do
            // SuperComputador por trás. /opta é o apelido que pegou no grupo.
            case 'opta':
            case 'analista':
            case 'chances':
                return wcOpta($pdo, $arg, $ligaDoGrupo);

            /* O fantasy da NBA. Os dois jeitos de escrever entram: o nome
               é uma brincadeira com "escala aí", e no grupo ele sai dos
               dois jeitos. */
            case 'escaleai':
            case 'escalaai':
            case 'escalai':
            case 'fantasynba':
                return wcEscaleAi($pdo);

            case 'aceitar':
            case 'recusar':
                // Sem código, no Gameplay: é o leilão feito pelo WhatsApp.
                if ($arg === '' && $grupoJid !== '') {
                    require_once __DIR__ . '/../backend/leilao_whats.php';
                    $r = lwDecidirNoGrupo($pdo, $cmd, $deQuem, $grupoJid);
                    if ($r !== null) return $r;
                }
                return wcDecidirPropostaDeLeilao($pdo, $cmd, $arg, $deQuem);

            case 'confronto':
            case 'duelo':
                return wcConfronto($pdo, $arg, $ligaDoGrupo);

            case 'comparartime':
            case 'comparartimes':
            case 'compararelenco':
                return wcCompararTimes($pdo, $arg, $ligaDoGrupo);

            case 'comparar':
            case 'compara':
            case 'vs':
                return wcComparar($pdo, $arg, $ligaDoGrupo);

            // /trades e /trocas sao a MESMA porta: o feed das ultimas
            // trocas. Quem quer o ranking digita o sufixo — /tradesaceitas.
            // Sem o 'trades' aqui, a mesma palavra em ingles caia no
            // catalogo de estatisticas e trazia coisa diferente do /trocas.
            case 'trocas':
            case 'troca':
            case 'trades':
            case 'trade':
                return wcTrocas($pdo, $arg, $ligaDoGrupo);

            // ── A escala das lives ─────────────────────────────────────
            // Uma função, um comando. Poderia ser um só com argumento
            // (/escala comentarista), mas no grupo o que a pessoa lê é a
            // lista de comandos — e comando que se copia e manda erra
            // menos que comando que se digita com complemento.
            case 'comentarista':
            case 'narrador':
            case 'operacional':
            case 'transmissao':
            case 'transmissão':
                return wcEscalaTopar($pdo, $cmd === 'transmissão' ? 'transmissao' : $cmd,
                                     $arg, $deQuem, $ligaDoGrupo);

            case 'sair':
                return wcEscalaSair($pdo, $arg, $deQuem, $ligaDoGrupo);

            case 'verescala':
                return wcEscalaVer($pdo, $arg, $deQuem, $ligaDoGrupo);

            case 'escala':
                return wcEscalaChamar($pdo, $arg, $deQuem, $ligaDoGrupo);

            // O leilão do jogo da semana. Cada grupo tem a sua liga, então
            // sem argumento responde a liga DAQUELE grupo — quem pergunta no
            // Chat Off da NEXT quer o jogo da NEXT, não o da ELITE.
            // A loteria do draft: quem entra e com que chance, ou a ordem já
            // sorteada. Como o jogo da semana, sem argumento responde a liga
            // DAQUELE grupo.
            case 'loteria':
            case 'lottery':
                require_once __DIR__ . '/../backend/loteria_grupos.php';
                $lg = trim($arg) !== '' ? wcNormalizarLiga(trim($arg)) : null;
                if (!$lg) $lg = strtoupper((string)($ligaDoGrupo ?? '')) ?: 'ELITE';
                return loteriaTexto($pdo, $lg);

            /* A ordem do draft e o que já saiu. Aceita liga e rodada em
               qualquer ordem — "/draft elite 2" e "/draft 2 elite" são a
               mesma pergunta, e no grupo ninguém lembra da sintaxe. Sem
               liga, vale a do grupo. */
            case 'draft':
                require_once __DIR__ . '/../backend/draft_bot.php';
                $lgD = null; $rdD = null; $sobrouD = [];
                foreach (preg_split('/\s+/u', trim($arg), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $pedaco) {
                    if (ctype_digit($pedaco)) { $rdD = (int)$pedaco; continue; }
                    if ($n = wcNormalizarLiga($pedaco)) { $lgD = $n; continue; }
                    $sobrouD[] = $pedaco;   // não é liga nem rodada
                }
                /* Palavra que não é liga vira aviso, e não a liga do grupo:
                   "/draft rize" respondendo a ELITE em silêncio faz a pessoa
                   ler a tabela errada achando que leu a certa. */
                if (!$lgD && $sobrouD) {
                    return 'Não conheço a liga *' . $sobrouD[0] . "*. Use ELITE, NEXT, RISE ou ROOKIE — ou só */draft* pra ver a do grupo.";
                }
                if (!$lgD) $lgD = strtoupper((string)($ligaDoGrupo ?? '')) ?: 'ELITE';
                return draftBotTexto($pdo, $lgD, $rdD);

            /* Quanto vale cada conquista. Sem liga, vale a do grupo — e a
               liga importa: só a ELITE tem NBA Cup. */
            case 'pontuacao':
            case 'pontuação':
                require_once __DIR__ . '/../backend/pontuacao_ranking.php';
                $lgP = trim($arg) !== '' ? wcNormalizarLiga(trim($arg)) : null;
                if (!$lgP && trim($arg) !== '') {
                    return 'Não conheço a liga *' . trim($arg) . "*. Use ELITE, NEXT, RISE ou ROOKIE — ou só */pontuacao* pra ver a do grupo.";
                }
                if (!$lgP) $lgP = strtoupper((string)($ligaDoGrupo ?? '')) ?: 'ELITE';
                return pontuacaoTextoBot($lgP);

            case 'jogosemana':
            case 'jogodasemana':
                require_once __DIR__ . '/../backend/leilao_semana.php';
                $lg = trim($arg) !== '' ? wcNormalizarLiga(trim($arg)) : null;
                if (!$lg) $lg = strtoupper((string)($ligaDoGrupo ?? '')) ?: 'ELITE';
                return leilaoSemanaTexto($pdo, $lg);

            case 'apostasresultado':
            case 'apostasresultados':
            case 'resultadoapostas':
                require_once __DIR__ . '/../backend/apostas.php';
                return apostasTextoResultados($pdo, 10);

            // Os eventos abertos, com as odds de agora. Sem argumento vem
            // tudo; com um, filtra a categoria (/eventos futebol).
            case 'eventos':
            case 'evento':
                require_once __DIR__ . '/../games/core/enquetes_motor.php';
                return enqTextoBot($pdo, trim($arg));

            /* /duvida — qualquer pergunta sobre o app, a liga e os dados dela.
               Nasceu /edital, lendo só o PDF, e respondia "qual é a regra"
               quando a pergunta do grupo é "como funciona isso" e "quem foi
               campeão da T1". Um nome só, a pedido da organização: /edital,
               /regras e /regulamento saíram, porque cada apelido a mais é uma
               forma diferente de chamar a mesma coisa e um jeito a mais de a
               liga achar que são comandos diferentes. */
            case 'duvida':
            case 'duvidas':
                /* Desligado, não removido: devolve null, que é o mesmo que o
                   switch faz com comando inexistente — silêncio no grupo, e
                   no privado a linha de "não conheço esse comando". Quem
                   religar pelo WC_DUVIDA_LIGADA tem a chamada logo abaixo. */
                if (!WC_DUVIDA_LIGADA) return null;
                return wcDuvida($pdo, $arg, $ligaDoGrupo, $deQuem, $grupoJid, $gatilho);

            // /edital voltou, mas SECO: só o texto do edital da liga do grupo,
            // só o que foi perguntado. O /duvida continua sendo o que conversa.
            case 'edital':
                return wcEdital($pdo, $arg, $ligaDoGrupo);

            // Quem está fora das regras na liga do grupo: elenco fora da
            // faixa, acima do teto ou abaixo do piso. Mesma conta do card do
            // admin — número diferente entre bot e site é discussão na certa.
            case 'irregulares':
            case 'irregular':
                return wcIrregulares($pdo, $arg, $ligaDoGrupo);

            // A Copa do Mundo do Games. Sem argumento mostra a copa em
            // andamento; com um número, aquela copa — pra conferir uma
            // antiga sem ter que abrir o site.
            case 'vercopa':
            case 'copa':
                require_once __DIR__ . '/../games/core/copa_motor.php';
                return copaTextoAgora($pdo, ctype_digit(trim($arg)) ? (int)trim($arg) : null);

            // O manual, pra fixar no grupo. Separado do /escala de propósito:
            // a chamada é do momento e some na rolagem; este responde sempre
            // igual, e é o que quem chega depois precisa achar.
            case 'live':
            case 'lives':
                require_once __DIR__ . '/../backend/escala_live.php';
                return escalaTextoAjuda();

            // Os "meus": respondem sobre o time de quem digitou, sem precisar
            // dizer o nome. Dependem do telefone estar certo no cadastro — foi
            // por isso que saíram do ar em agosto e voltaram só depois de os
            // números serem padronizados.
            case 'meutime':
            case 'meuelenco':
                return wcMeuElenco($pdo, $deQuem, $ligaDoGrupo);

            case 'meucap':
            case 'minhafolha':
                return wcMeuCap($pdo, $deQuem, $ligaDoGrupo);

            // As chances do próprio time, do mesmo pacote que o /opta lê.
            case 'meuopta':
            case 'minhaschances':
                return wcMeuOpta($pdo, $deQuem, $ligaDoGrupo);

            case 'meutblock':
            case 'meutradeblock':
                return wcMeuTradeBlock($pdo, $deQuem, $ligaDoGrupo);

            case 'tblock':
            case 'tradeblock':
                // Aceita time ("lakers") ou posição ("PG"). O $deQuem descobre
                // a liga quando a pergunta vem no privado, sem grupo.
                return wcTradeBlockDeTime($pdo, $arg, $ligaDoGrupo, $deQuem);

            case 'minhaspicks':
            case 'meuspicks':
                return wcMinhasPicks($pdo, $deQuem, $ligaDoGrupo);

            case 'minhastrades':
            case 'minhastrocas':
            case 'meustrades':
                return wcMinhasTrades($pdo, $deQuem, $ligaDoGrupo);

            // Fantasy FBA: o meu pelo telefone, o dos outros pelo nome do time.
            case 'meufantasy':
            case 'meucartola':
                return wcMeuFantasy($pdo, $deQuem);

            case 'fantasy':
            case 'cartola':
                return wcFantasy($pdo, $arg, $deQuem);

            case 'lendas':
            case 'lenda':
                return wcLendas($pdo, $arg, $ligaDoGrupo);

            case 'emtela':
            case 'slots':
            case 'slot':
            case 'vagas':
                return wcSlotsTela($pdo, $arg, $ligaDoGrupo);

            case 'hall':
            case 'halldafama':
                return wcHall($pdo, $arg, $ligaDoGrupo);

            case 'premios':
            case 'prêmios':
            case 'premio':
                return wcPremios($pdo, $arg, $ligaDoGrupo);

            case 'guia':
                return "*Guia do GM:* https://fbabrasil.com.br/guia.php";

            // Só admin, e só dentro do grupo que vai receber o quiz.
            case 'quizaqui':
                return wcQuizAqui($pdo, $deQuem, $grupoJid);

            /* ── COMANDOS DE ADMIN ───────────────────────────────────────
               Respondem em DOIS lugares ao mesmo tempo: grupo marcado como
               grupo de admin e pessoa que administra alguma liga. Faltando
               qualquer um dos dois, `null` — que é como este switch diz "não
               é comando meu", e o bot fica calado. Um "você não pode" contaria
               ao grupo dos GMs que estes comandos existem.
               A tranca inteira mora em backend/bot_admin.php. */
            case 'adminaqui':
                require_once __DIR__ . '/../backend/bot_admin.php';
                return botAdminMarcarGrupo($pdo, $deQuem, $grupoJid,
                    !in_array(mb_strtolower(trim($arg)), ['off', 'nao', 'não', '0'], true));

            case 'timesstatus':
            case 'statustimes':
            case 'elencos':
                require_once __DIR__ . '/../backend/bot_admin.php';
                $ligasAdm = botAdminPermitido($pdo, $deQuem, $grupoJid);
                if (!$ligasAdm) return null;
                return botAdminTimesStatus($pdo, $arg, $ligasAdm, $ligaDoGrupo);

            /* /admin é o índice deles. Fica fora do /ajuda de propósito:
               aquele é o cartaz do grupo dos GMs, e comando que só funciona
               no grupo de admin lá vira pergunta de quem não pode usar. */
            case 'admin':
            case 'ajudaadmin':
            case 'comandosadmin':
                require_once __DIR__ . '/../backend/bot_admin.php';
                $ligasAdm = botAdminPermitido($pdo, $deQuem, $grupoJid);
                if (!$ligasAdm) return null;
                return botAdminAjuda($ligasAdm);

            /* A venda de slot da próxima live. Abrir é ANTECIPAR: ela abre
               sozinha no horário e fecha sozinha quando a live começa, então
               não mexe em quem já comprou e não passa pelo /ok. */
            case 'abrirtela':
                require_once __DIR__ . '/../backend/bot_admin.php';
                $ligasAdm = botAdminPermitido($pdo, $deQuem, $grupoJid);
                if (!$ligasAdm) return null;
                [$ligaAlvo, $erroLiga] = botAdminLigaDoComando($arg, $ligasAdm, $ligaDoGrupo);
                if ($ligaAlvo === null) return $erroLiga;
                $euAdmin = botAdminUsuario($pdo, $deQuem);
                return botAdminTela($pdo, $ligaAlvo, (int)($euAdmin['id'] ?? 0));

            case 'fases':
            case 'janelas':
                require_once __DIR__ . '/../backend/bot_admin.php';
                $ligasAdm = botAdminPermitido($pdo, $deQuem, $grupoJid);
                if (!$ligasAdm) return null;
                return botAdminFases($pdo, $arg, $ligasAdm, $ligaDoGrupo);

            /* Os que MEXEM não fazem nada na hora: preparam e devolvem um
               código. No grupo não existe "tem certeza?" — o dedo escorrega,
               o comando sai, e abrir a free agency três dias antes é a liga
               inteira correndo pros free agents. */
            case 'abrir':
            case 'fechar':
                require_once __DIR__ . '/../backend/bot_admin.php';
                $ligasAdm = botAdminPermitido($pdo, $deQuem, $grupoJid);
                if (!$ligasAdm) return null;
                return botAdminPedirFase($pdo, $arg, $cmd === 'abrir', $ligasAdm,
                                         $ligaDoGrupo, $grupoJid, $deQuem);

            case 'atualizarcap':
            case 'recalcularcap':
                require_once __DIR__ . '/../backend/bot_admin.php';
                $ligasAdm = botAdminPermitido($pdo, $deQuem, $grupoJid);
                if (!$ligasAdm) return null;
                return botAdminPedirCap($pdo, $arg, $ligasAdm, $ligaDoGrupo, $grupoJid, $deQuem);

            case 'iniciardraft':
            case 'comecardraft':
                require_once __DIR__ . '/../backend/bot_admin.php';
                $ligasAdm = botAdminPermitido($pdo, $deQuem, $grupoJid);
                if (!$ligasAdm) return null;
                [$ligaAlvo, $erroLiga] = botAdminLigaDoComando($arg, $ligasAdm, $ligaDoGrupo);
                if ($ligaAlvo === null) return $erroLiga;
                return botAdminPedirConfirmacao($pdo, $grupoJid, $deQuem, "draft|{$ligaAlvo}",
                    "Iniciar o draft da {$ligaAlvo} — a 1ª rodada abre e o relógio é armado");

            case 'relogio':
            case 'iniciarrelogio':
                require_once __DIR__ . '/../backend/bot_admin.php';
                $ligasAdm = botAdminPermitido($pdo, $deQuem, $grupoJid);
                if (!$ligasAdm) return null;
                [$ligaAlvo, $erroLiga] = botAdminLigaDoComando($arg, $ligasAdm, $ligaDoGrupo);
                if ($ligaAlvo === null) return $erroLiga;
                return botAdminPedirConfirmacao($pdo, $grupoJid, $deQuem, "relogio|{$ligaAlvo}",
                    "Ligar o relógio do draft da {$ligaAlvo} AGORA — 3 min por pick, e o bot chama a vez no Gameplay");

            /* /leilao NO GRUPO é coisa de admin — no privado do bot ele é o do
               GM, com as regras dele, e quem trata aquele é o webhook.
               "/leilao aceitar" e "/leilao recusar" continuam sendo decisão do
               dono sobre a proposta da vez, e passam direto. */
            case 'leilao':
            case 'leilão':
                if (in_array(mb_strtolower(trim($arg)), ['aceitar', 'aceito', 'recusar', 'recuso'], true)) {
                    require_once __DIR__ . '/../backend/leilao_whats.php';
                    return lwDecidirNoGrupo($pdo, str_starts_with(mb_strtolower(trim($arg)), 'aceit') ? 'aceitar' : 'recusar',
                                            $deQuem, $grupoJid);
                }
                require_once __DIR__ . '/../backend/bot_admin.php';
                $ligasAdm = botAdminPermitido($pdo, $deQuem, $grupoJid);
                if (!$ligasAdm) return null;
                return botAdminPedirLeilao($pdo, $arg, $ligasAdm, $ligaDoGrupo, $grupoJid, $deQuem);

            /* ── ATUALIZAR O ELENCO POR FOTO ─────────────────────────────
               A foto vem colada no evento pelo relay (fba_midia). O /ok e o /cancelar
               de quem tem um pedido em aberto valem pra ele; quem não tem cai no
               /ok de admin de sempre. @see backend/elenco_foto.php */
            case 'atualizarelenco':
            case 'atualizar-elenco':
            case 'elencofoto':
                require_once __DIR__ . '/../backend/elenco_foto.php';
                return efPedir($pdo, $arg, $deQuem, $ligaDoGrupo, $midia);

            case 'cancelar':
                require_once __DIR__ . '/../backend/elenco_foto.php';
                return efCancelar($pdo, $deQuem);   // sem pedido em aberto: null = silêncio

            case 'ok':
            case 'confirmar':
                require_once __DIR__ . '/../backend/elenco_foto.php';
                $gravou = efConfirmar($pdo, $deQuem);
                if ($gravou !== null) return $gravou;
                require_once __DIR__ . '/../backend/bot_admin.php';
                $ligasAdm = botAdminPermitido($pdo, $deQuem, $grupoJid);
                if (!$ligasAdm) return null;
                return botAdminConfirmar($pdo, $arg, $grupoJid, $deQuem, $ligasAdm);

            default:
                // Um comando por estatística (/idasplayoffs, /4a0, /rivalidades…).
                // Não estão listados um por um de propósito: quem sabe quais
                // existem é o catálogo em backend/estatisticas_bot.php, e
                // repetir os nomes aqui seria uma segunda lista pra manter.
                require_once __DIR__ . '/../backend/estatisticas_bot.php';
                $est = ebResponder($pdo, $cmd, $ligaDoGrupo);
                if ($est !== null) return $est;

                return null;
        }
    } catch (Throwable $e) {
        // Erro meu não pode virar stack trace no grupo.
        error_log('[whatsapp-cmd] ' . $cmd . ': ' . $e->getMessage());
        return 'Deu erro aqui ao buscar isso. Avisa o admin.';
    }
}

/**
 * /irregulares — quem está fora das regras na liga do grupo.
 *
 * O mesmo que o admin vê no site, no grupo: elenco fora de 14–15, acima do
 * teto ou abaixo do piso. A conta sai de capTimesIrregulares(), a mesma do
 * card — bot e site dizendo números diferentes sobre o cap de um time é
 * discussão garantida.
 *
 * Aberto pra liga inteira de propósito: quem está irregular precisa saber, e
 * hoje só descobre quando alguém do administrativo avisa.
 */
function wcIrregulares(PDO $pdo, string $arg, ?string $ligaDoGrupo): string
{
    require_once __DIR__ . '/../backend/salary_cap.php';

    $liga = strtoupper(trim($arg)) ?: strtoupper((string)($ligaDoGrupo ?? ''));
    if (!in_array($liga, ['ELITE', 'NEXT', 'RISE', 'ROOKIE'], true)) {
        return "Diga a liga: */irregulares elite*, *next*, *rise* ou *rookie*.";
    }

    $res = capTimesIrregulares($pdo, $liga);
    $times = $res['times'];
    if (!$times) {
        return "✅ *{$liga}* — está todo mundo em ordem.\n_Elenco entre "
             . ELENCO_MIN . " e " . ELENCO_MAX . ", dentro da faixa de cap._";
    }

    /* Separado por MOTIVO, e não uma lista corrida: quem abre isso quer saber
       o que precisa fazer, e "falta jogador" e "está acima do teto" se
       resolvem de jeitos diferentes. */
    $porElenco = [];
    $porCap    = [];
    foreach ($times as $t) {
        $elenco = null; $cap = null;
        foreach ($t['motivos'] as $m) {
            if ($m['tipo'] === 'elenco') $elenco = $m;
            else $cap = $m;
        }
        $linha = '• *' . $t['nome'] . '* — ';
        $partes = [];
        if ($elenco) $partes[] = $elenco['texto'] . ' (' . $elenco['detalhe'] . ')';
        if ($cap)    $partes[] = $cap['texto'];
        $linha .= implode(' · ', $partes);

        if ($elenco) $porElenco[] = $linha;
        else         $porCap[] = $linha;
    }

    $l = ["⚠️ *IRREGULARES · {$liga}*", ''];
    if ($porElenco) {
        $l[] = '*Elenco fora de ' . ELENCO_MIN . '–' . ELENCO_MAX . '*';
        $l = array_merge($l, $porElenco);
        $l[] = '';
    }
    if ($porCap) {
        $l[] = '*Fora da faixa de cap*';
        $l = array_merge($l, $porCap);
        $l[] = '';
    }
    $n = count($times);
    $l[] = "_{$n} de {$res['total_times']} times da liga._";
    return implode("\n", $l);
}
