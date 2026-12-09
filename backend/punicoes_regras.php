<?php
/**
 * O MOTOR DA PUNIÇÃO: quanto tempo ela vale e quem está cumprindo o quê.
 *
 * Uma régua só, consultada por todo mundo — trades, free agency, draft, leilão
 * e a tag do time. Antes cada endpoint tinha a sua cópia (isTeamTradeBanned em
 * api/trades.php, isTeamFaBanned em api/free-agency.php), as duas com o mesmo
 * erro de contagem, e nada disso valia pra perda de pick, que era aplicada na
 * mão.
 *
 * O ERRO QUE ISTO CORRIGE. A pena só sabia contar em ciclo:
 *
 *     $banUntil = $currentCycle;                      // "esta temporada"
 *     if ($scope === 'next') $banUntil = $cycle + 1;  // "a próxima"
 *     ...
 *     return $currentCycle > 0 && $currentCycle <= $banUntil;
 *
 * Ciclo são DUAS temporadas. Então "Trades bloqueadas por uma temporada"
 * prendia o time por duas, e "próxima temporada" prendia por quatro. O admin
 * lia um prazo na tela e o time cumpria outro.
 *
 * Aqui temporada é temporada e ciclo é ciclo. O ciclo é o mesmo do reset de
 * trades — ceil(season_number / 2), a conta que api/seasons.php já usa —,
 * que é o "ciclo de trades (duas temporadas)" de que os editais falam.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/punicoes_catalogo.php';

/* ─────────────────────────────────────────────────────────────────────
   ONDE ISSO MORA
   ───────────────────────────────────────────────────────────────────── */

function punicaoGarantirEsquema(PDO $pdo): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;

    /* ── DDL DENTRO DE TRANSAÇÃO É COMMIT IMPLÍCITO ───────────────────
       CREATE TABLE e ALTER TABLE fecham a transação aberta no MySQL, em
       silêncio: o que já tinha sido escrito fica gravado e o resto do
       trabalho passa a rodar solto, então o rollBack() de um catch lá na
       frente não desfaz mais nada.

       Encontrado em 13/10/2026 e não é hipótese: o aceite de uma troca de
       3+ times chama getTeamMaxTrades() → punicaoEfeitoAtivo() → esta
       função, DENTRO da transação. Numa tripla que falhava no meio (uma
       pick que já não era mais do dono), as picks anteriores ficavam
       transferidas e a troca voltava pra "pendente" — metade executada. Dá
       pra medir: `inTransaction()` era `true` antes do loop de limites e
       `false` logo depois dele.

       Em transação, então, esta função não cria nada: só responde se as
       tabelas já existem. A criação acontece na primeira chamada fora de
       transação, que é o caso normal — qualquer tela de punição, o cron, o
       próprio admin. O mesmo cuidado que api/players.php já tomava com as
       tabelas de waiver, pelo mesmo motivo. */
    if ($pdo->inTransaction()) {
        try {
            $tem = (bool)$pdo->query("SHOW TABLES LIKE 'team_punishments'")->fetch();
        } catch (Throwable $e) {
            $tem = false;
        }
        return $tem;   // sem memorizar: fora da transação ela ainda vai criar
    }

    $ok = false;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS punicao_infracoes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            league VARCHAR(20) NOT NULL,
            codigo VARCHAR(8) NOT NULL,
            titulo VARCHAR(160) NOT NULL,
            artigo VARCHAR(60) NULL,
            ordem INT NOT NULL DEFAULT 0,
            ativa TINYINT(1) NOT NULL DEFAULT 1,
            criada_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_infracao (league, codigo),
            INDEX idx_infracao_liga (league, ativa, ordem)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        /* O degrau é a linha "2ª ocorrência: perde a pick + fica sem trocar".
           Ocorrência 0 é a pena que não escala — o edital escreve "já na 1ª
           ocorrência" e "de forma irrecorrível" em várias infrações. */
        $pdo->exec("CREATE TABLE IF NOT EXISTS punicao_degraus (
            id INT AUTO_INCREMENT PRIMARY KEY,
            infracao_id INT NOT NULL,
            ocorrencia TINYINT NOT NULL DEFAULT 1,
            efeitos TEXT NOT NULL,
            UNIQUE KEY uniq_degrau (infracao_id, ocorrencia),
            FOREIGN KEY (infracao_id) REFERENCES punicao_infracoes(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        foreach ([
            'infracao_id'  => 'ALTER TABLE team_punishments ADD COLUMN infracao_id INT NULL',
            'ocorrencia'   => 'ALTER TABLE team_punishments ADD COLUMN ocorrencia TINYINT NULL',
            'efeitos_json' => 'ALTER TABLE team_punishments ADD COLUMN efeitos_json TEXT NULL',
            'vigencia'       => "ALTER TABLE team_punishments ADD COLUMN vigencia VARCHAR(20) NULL",
            'vigencia_desde' => 'ALTER TABLE team_punishments ADD COLUMN vigencia_desde INT NULL',
            'vigencia_ate'   => 'ALTER TABLE team_punishments ADD COLUMN vigencia_ate INT NULL',
            /* JÁ CUMPRIDA: a punição fica registrada, mas não pune.
               Acontece sempre que o GM já pagou a pena fora do sistema — o
               admin aplicou na mão antes de a tela existir, ou a infração
               virou acordo no grupo. Registrar mesmo assim importa, porque a
               reincidência conta o degrau seguinte; o que não pode é cobrar
               duas vezes. Nasce 0: punição nova pune. */
            'ja_cumprida'    => 'ALTER TABLE team_punishments ADD COLUMN ja_cumprida TINYINT(1) NOT NULL DEFAULT 0',
        ] as $col => $sql) {
            try {
                if ($pdo->query("SHOW COLUMNS FROM team_punishments LIKE '{$col}'")->rowCount() === 0) {
                    $pdo->exec($sql);
                }
            } catch (Throwable $e) { /* tabela ainda não existe: api/punicoes.php cria */ }
        }

        /* A pick PARA DE SER APAGADA. Antes a punição dava DELETE na linha de
           `picks`, e o time continuava escolhendo: draftSincronizarOrdem() lê
           o dono a partir de `picks` e deixa a vaga como está quando não acha
           pick nenhuma ("não é o caso desta função inventar dono"). Ou seja, a
           punição mais usada da liga não tirava ninguém do draft.

           Agora a pick fica, marcada. Quem lê a ordem mostra PUNIDO e pula, e
           a Trade Machine se recusa a negociá-la. */
        try {
            if ($pdo->query("SHOW COLUMNS FROM picks LIKE 'punicao_id'")->rowCount() === 0) {
                $pdo->exec('ALTER TABLE picks ADD COLUMN punicao_id INT NULL DEFAULT NULL');
            }
        } catch (Throwable $e) {}

        $ok = true;
    } catch (Throwable $e) {
        error_log('[punicoes] esquema: ' . $e->getMessage());
    }
    return $ok;
}

/* ─────────────────────────────────────────────────────────────────────
   TEMPORADA E CICLO
   ───────────────────────────────────────────────────────────────────── */

/**
 * Em que temporada e em que ciclo a liga está agora.
 *
 * O ciclo sai da temporada, não de teams.current_cycle: aquela coluna é um
 * cache sincronizado na virada e um time que entrou depois fica com o número
 * velho. A conta é a mesma de api/seasons.php — temporadas 1-2 no ciclo 1,
 * 3-4 no ciclo 2.
 */
function punicaoMomentoDaLiga(PDO $pdo, string $league): array
{
    require_once __DIR__ . '/helpers.php';
    $t = temporadaAtivaDaLiga($pdo, $league);
    $temporada = (int)($t['season_number'] ?? 0);
    if ($temporada <= 0) {
        try {
            $st = $pdo->prepare('SELECT MAX(current_cycle) FROM teams WHERE league = ?');
            $st->execute([strtoupper(trim($league))]);
            $ciclo = (int)($st->fetchColumn() ?: 0);
        } catch (Throwable $e) { $ciclo = 0; }
        return ['temporada' => 0, 'ciclo' => $ciclo];
    }
    return ['temporada' => $temporada, 'ciclo' => (int)ceil($temporada / 2)];
}

/**
 * De uma duração do catálogo para o par (o que contar, até quando).
 *
 * `evento` é a pena que acontece de uma vez — perder a pick, anular a troca.
 * Não tem prazo pra correr, então não entra na conta de "está cumprindo".
 */
function punicaoVigenciaDe(string $duracao, int $temporada, int $ciclo): array
{
    /* O `desde` existe por causa do "na temporada subsequente" do edital: essa
       pena NÃO vale no resto da temporada em que a infração aconteceu, começa
       na virada. Sem ele eu repetiria o erro que vim consertar, só na outra
       direção — prendendo antes da hora em vez de depois. */
    return match (strtoupper(trim($duracao))) {
        'TEMPORADA'      => ['vigencia' => 'TEMPORADA', 'desde' => $temporada,     'ate' => $temporada],
        'TEMPORADA_NEXT' => ['vigencia' => 'TEMPORADA', 'desde' => $temporada + 1, 'ate' => $temporada + 1],
        'CICLO'          => ['vigencia' => 'CICLO',     'desde' => $ciclo,         'ate' => $ciclo],
        'CICLO_NEXT'     => ['vigencia' => 'CICLO',     'desde' => $ciclo + 1,     'ate' => $ciclo + 1],
        'PERMANENTE'     => ['vigencia' => 'PERMANENTE','desde' => null,           'ate' => null],
        default          => ['vigencia' => 'EVENTO',    'desde' => null,           'ate' => null],
    };
}

/** A pena já começou e ainda não acabou? */
function punicaoVigente(?string $vigencia, ?int $ate, int $temporada, int $ciclo, ?int $desde = null): bool
{
    return match (strtoupper(trim((string)$vigencia))) {
        'TEMPORADA'  => $ate !== null && $temporada > 0
                        && $temporada <= $ate && ($desde === null || $temporada >= $desde),
        'CICLO'      => $ate !== null && $ciclo > 0
                        && $ciclo <= $ate && ($desde === null || $ciclo >= $desde),
        'PERMANENTE' => true,
        default      => false,   // evento não corre no tempo
    };
}

/** Já começou, ou é pena marcada pra virada? */
function punicaoAindaNaoComecou(?string $vigencia, ?int $desde, int $temporada, int $ciclo): bool
{
    if ($desde === null) return false;
    return match (strtoupper(trim((string)$vigencia))) {
        'TEMPORADA' => $temporada > 0 && $temporada < $desde,
        'CICLO'     => $ciclo > 0 && $ciclo < $desde,
        default     => false,
    };
}

/** "até a temporada 5" / "a partir da temporada 3" — o que a tela mostra. */
function punicaoVigenciaTexto(?string $vigencia, ?int $ate, ?int $desde = null, int $temporada = 0, int $ciclo = 0): string
{
    $v = strtoupper(trim((string)$vigencia));
    if ($v === 'PERMANENTE') return 'sem prazo, até ser revertida';
    if ($v !== 'TEMPORADA' && $v !== 'CICLO') return 'aplicada de uma vez';

    $unidade = $v === 'TEMPORADA' ? 'temporada' : 'ciclo';
    $comeca  = punicaoAindaNaoComecou($v, $desde, $temporada, $ciclo);

    if ($comeca) {
        [$em, $de, $ata] = $v === 'TEMPORADA' ? ['na', 'da', 'até a'] : ['no', 'do', 'até o'];
        return $desde === $ate
            ? "só {$em} {$unidade} " . (int)$desde
            : "{$de} {$unidade} " . (int)$desde . " {$ata} " . (int)$ate;
    }
    return $v === 'TEMPORADA'
        ? 'até o fim da temporada ' . (int)$ate
        : 'até o fim do ciclo ' . (int)$ate . ' (2 temporadas)';
}

/* ─────────────────────────────────────────────────────────────────────
   QUEM ESTÁ CUMPRINDO O QUÊ
   ───────────────────────────────────────────────────────────────────── */

/**
 * Os efeitos que pesam sobre o time AGORA.
 *
 * @return array<string,array> efeito => ['valor','vigencia','ate','texto','punicao_id','infracao']
 */
function punicaoEfeitosAtivos(PDO $pdo, int $teamId): array
{
    static $cache = [];
    if (isset($cache[$teamId])) return $cache[$teamId];
    if (!punicaoGarantirEsquema($pdo)) return $cache[$teamId] = [];

    try {
        $st = $pdo->prepare('SELECT league FROM teams WHERE id = ?');
        $st->execute([$teamId]);
        $league = (string)($st->fetchColumn() ?: '');
        if ($league === '') return $cache[$teamId] = [];

        $m = punicaoMomentoDaLiga($pdo, $league);

        $st = $pdo->prepare("SELECT tp.id, tp.efeitos_json, tp.vigencia, tp.vigencia_desde, tp.vigencia_ate,
                                    i.titulo AS infracao, i.artigo
                               FROM team_punishments tp
                          LEFT JOIN punicao_infracoes i ON i.id = tp.infracao_id
                              WHERE tp.team_id = ? AND tp.reverted_at IS NULL
                                AND tp.ja_cumprida = 0
                                AND tp.efeitos_json IS NOT NULL
                           ORDER BY tp.id ASC");
        $st->execute([$teamId]);

        $saida = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $efeitos = json_decode((string)$p['efeitos_json'], true);
            if (!is_array($efeitos)) continue;

            foreach ($efeitos as $e) {
                $nome = strtoupper(trim((string)($e['efeito'] ?? '')));
                if (!isset(PUNICAO_EFEITOS[$nome])) continue;

                /* A vigência pode ser por efeito (a mesma infração dá rotação
                   por uma temporada e trade ban pelo ciclo) ou da punição
                   inteira. A do efeito manda. */
                $vig   = $e['vigencia'] ?? $p['vigencia'];
                $ate   = array_key_exists('ate', $e) ? $e['ate'] : $p['vigencia_ate'];
                $desde = array_key_exists('desde', $e) ? $e['desde'] : $p['vigencia_desde'];
                $ate   = $ate === null ? null : (int)$ate;
                $desde = $desde === null ? null : (int)$desde;
                if (!punicaoVigente($vig, $ate, $m['temporada'], $m['ciclo'], $desde)) continue;

                /* Duas punições com o mesmo efeito: fica a que dura mais. Quem
                   pergunta quer saber até quando está preso, não quantas penas
                   somou. PERMANENTE (ate = null) ganha de qualquer prazo. */
                $atual = $saida[$nome] ?? null;
                $mandaEsta = $atual === null
                    || $ate === null
                    || ($atual['ate'] !== null && (int)$ate > (int)$atual['ate']);

                $linha = [
                    'valor'      => isset($e['valor']) ? (int)$e['valor'] : null,
                    'vigencia'   => strtoupper(trim((string)$vig)),
                    'desde'      => $desde,
                    'ate'        => $ate,
                    'texto'      => punicaoVigenciaTexto($vig, $ate, $desde, $m['temporada'], $m['ciclo']),
                    'label'      => PUNICAO_EFEITOS[$nome]['label'],
                    'tag'        => PUNICAO_EFEITOS[$nome]['tag'],
                    'punicao_id' => (int)$p['id'],
                    'infracao'   => $p['infracao'] ?: null,
                    'artigo'     => $p['artigo'] ?: null,
                ];

                /* PERDA_TRADES soma: duas penas de 8 e de 1 tiram 9 do ciclo,
                   não 8. É a única em que "fica a maior" seria perdão. */
                if ($nome === 'PERDA_TRADES' && $atual !== null) {
                    $linha['valor'] = (int)$atual['valor'] + (int)$linha['valor'];
                    $linha['ate']   = ($atual['ate'] === null || $ate === null)
                        ? null : max((int)$atual['ate'], (int)$ate);
                    $saida[$nome] = $linha;
                    continue;
                }

                if ($mandaEsta) $saida[$nome] = $linha;
            }
        }
        return $cache[$teamId] = $saida;
    } catch (Throwable $e) {
        error_log('[punicoes] efeitos ativos: ' . $e->getMessage());
        return $cache[$teamId] = [];
    }
}

/** Atalho: este efeito está pegando no time? Devolve os dados ou null. */
function punicaoEfeitoAtivo(PDO $pdo, int $teamId, string $efeito): ?array
{
    return punicaoEfeitosAtivos($pdo, $teamId)[strtoupper(trim($efeito))] ?? null;
}

/**
 * Em que degrau o time está nesta infração.
 *
 * A reincidência conta DENTRO DO CICLO, como os dois editais escrevem
 * ("conforme a reincidência dentro do mesmo ciclo de 2 temporadas"). Punição
 * de dois ciclos atrás não agrava a de hoje — e punição revertida some da
 * conta, porque reverter é dizer que não houve.
 */
function punicaoOcorrenciasNoCiclo(PDO $pdo, int $teamId, int $infracaoId): int
{
    if ($infracaoId <= 0 || !punicaoGarantirEsquema($pdo)) return 0;
    try {
        $st = $pdo->prepare('SELECT league FROM teams WHERE id = ?');
        $st->execute([$teamId]);
        $league = (string)($st->fetchColumn() ?: '');
        $m = punicaoMomentoDaLiga($pdo, $league);
        if ($m['ciclo'] <= 0) return 0;

        // O ciclo C cobre as temporadas 2C-1 e 2C.
        $de  = $m['ciclo'] * 2 - 1;
        $ate = $m['ciclo'] * 2;

        /* A temporada em que a punição foi aplicada não fica gravada, então o
           corte é pela data de início da temporada mais antiga do ciclo. */
        $st = $pdo->prepare("SELECT MIN(created_at) FROM seasons
                              WHERE league = ? AND season_number BETWEEN ? AND ?");
        $st->execute([$league, $de, $ate]);
        $desde = $st->fetchColumn();

        /* PENA JÁ CUMPRIDA CONTA AQUI, de propósito: ela não pune de novo,
           mas a infração aconteceu, e é a infração que move o degrau. Tirar
           daqui faria o reincidente voltar pra 1ª ocorrência só porque a
           primeira pena foi paga fora do sistema. */
        $sql = 'SELECT COUNT(*) FROM team_punishments
                 WHERE team_id = ? AND infracao_id = ? AND reverted_at IS NULL';
        $par = [$teamId, $infracaoId];
        if ($desde) { $sql .= ' AND created_at >= ?'; $par[] = $desde; }

        $st = $pdo->prepare($sql);
        $st->execute($par);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        error_log('[punicoes] ocorrências: ' . $e->getMessage());
        return 0;
    }
}

/**
 * O degrau que vale para a próxima ocorrência desta infração.
 *
 * @return array ['ocorrencia' => n, 'efeitos' => [...], 'fim_da_escala' => bool]
 */
function punicaoProximoDegrau(PDO $pdo, int $teamId, int $infracaoId): array
{
    $jaTeve = punicaoOcorrenciasNoCiclo($pdo, $teamId, $infracaoId);
    $proxima = $jaTeve + 1;

    $degraus = [];
    try {
        $st = $pdo->prepare('SELECT ocorrencia, efeitos FROM punicao_degraus
                              WHERE infracao_id = ? ORDER BY ocorrencia ASC');
        $st->execute([$infracaoId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $degraus[(int)$d['ocorrencia']] = json_decode((string)$d['efeitos'], true) ?: [];
        }
    } catch (Throwable $e) {
        error_log('[punicoes] degraus: ' . $e->getMessage());
    }
    if (!$degraus) return ['ocorrencia' => $proxima, 'efeitos' => [], 'fim_da_escala' => false];

    // Ocorrência 0: a pena é a mesma sempre ("já na 1ª ocorrência").
    if (isset($degraus[0])) {
        return ['ocorrencia' => $proxima, 'efeitos' => $degraus[0], 'fim_da_escala' => false];
    }

    /* Passou do último degrau: repete o último em vez de não punir nada. O
       edital termina a escala em "exclusão da liga", e quem chega lá não
       deixa de ser punido por ter passado do fim da tabela. */
    $maior = max(array_keys($degraus));
    $usa = $degraus[$proxima] ?? $degraus[$maior];
    return [
        'ocorrencia'    => $proxima,
        'efeitos'       => $usa,
        'fim_da_escala' => $proxima > $maior,
    ];
}

/* ─────────────────────────────────────────────────────────────────────
   A SEMENTE DO QUADRO
   ───────────────────────────────────────────────────────────────────── */

/**
 * Põe o quadro do edital no banco, uma vez por liga.
 *
 * Só INSERE o que falta: o admin pode corrigir um título ou trocar um degrau
 * pela tela sem que a próxima carga desfaça. Quadro é dado dele, não meu.
 */
function punicaoSemearQuadro(PDO $pdo, string $league): int
{
    if (!punicaoGarantirEsquema($pdo)) return 0;
    $league = strtoupper(trim($league));
    $novas = 0;
    try {
        foreach (punicaoQuadroSemente($league) as $i => [$codigo, $titulo, $artigo, $degraus]) {
            $st = $pdo->prepare('SELECT id FROM punicao_infracoes WHERE league = ? AND codigo = ?');
            $st->execute([$league, $codigo]);
            $id = (int)($st->fetchColumn() ?: 0);
            if ($id) continue;

            $pdo->prepare('INSERT INTO punicao_infracoes (league, codigo, titulo, artigo, ordem)
                           VALUES (?,?,?,?,?)')
                ->execute([$league, $codigo, $titulo, $artigo, $i + 1]);
            $id = (int)$pdo->lastInsertId();
            $novas++;

            $ins = $pdo->prepare('INSERT INTO punicao_degraus (infracao_id, ocorrencia, efeitos) VALUES (?,?,?)');
            foreach ($degraus as $ocorrencia => $efeitos) {
                $ins->execute([$id, (int)$ocorrencia, json_encode($efeitos, JSON_UNESCAPED_UNICODE)]);
            }
        }
    } catch (Throwable $e) {
        error_log('[punicoes] semear ' . $league . ': ' . $e->getMessage());
    }
    return $novas;
}

/* ─────────────────────────────────────────────────────────────────────
   PERDA DE PICK
   ───────────────────────────────────────────────────────────────────── */

/**
 * Tira a pick do time — SEM APAGAR A LINHA.
 *
 * Era o furo mais caro do sistema antigo: a punição dava DELETE em `picks`, e
 * o time seguia escolhendo normalmente. A ordem do draft é reescrita a partir
 * de `picks` por draftSincronizarOrdem(), que diz, com todas as letras, que
 * "vaga sem pick correspondente fica como está: não é o caso desta função
 * inventar dono". Sem pick, a vaga simplesmente ficava com quem estava lá.
 * Ou seja: a punição mais aplicada da liga não tirava ninguém do draft.
 *
 * Agora a pick fica e leva um carimbo. Quem lê a ordem mostra PUNIDO e pula a
 * vez; a Trade Machine se recusa a negociá-la.
 *
 * QUAL PICK. Os dois editais dizem a mesma coisa (ELITE art. 73; ROOKIE
 * art. 46): só a PRÓPRIA de 1ª rodada, a mais próxima. E se o time já
 * negociou a própria, a pena não pega a de terceiros — espera a próxima
 * temporada em que ele voltar a ter a dele.
 *
 * @return array ['ok'=>bool, 'pick_id'=>?int, 'ano'=>?int, 'motivo'=>string]
 */
function punicaoPerderPick(PDO $pdo, int $teamId, int $punicaoId, ?int $pickId = null): array
{
    if (!punicaoGarantirEsquema($pdo)) return ['ok' => false, 'pick_id' => null, 'ano' => null, 'motivo' => 'esquema'];
    try {
        /* PICK JÁ ESCOLHIDA NÃO SE PERDE.
           "A mais próxima" é quase sempre a do draft que está rodando — e se
           ele já escolheu com ela, tirá-la não pune nada: o jogador está no
           elenco e a vaga aparece como PUNIDO depois de ter sido usada. A
           pena tem que cair na próxima que ainda vale, que é o espírito do
           art. 73 (recai sobre a escolha própria... disponível).
           Mesma régua da Trade Machine, que também não deixa negociar pick
           gasta. @see backend/picks_usadas.php */
        require_once __DIR__ . '/picks_usadas.php';
        $usadas = picksJaUsadas($pdo, true);

        if ($pickId) {
            // Pick apontada a dedo pelo admin: vale qualquer uma que seja dele.
            $st = $pdo->prepare('SELECT id, season_year FROM picks WHERE id = ? AND team_id = ? AND punicao_id IS NULL');
            $st->execute([$pickId, $teamId]);
            $pick = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($pick && isset($usadas[(int)$pick['id']])) {
                return ['ok' => false, 'pick_id' => null, 'ano' => null,
                        'motivo' => 'Essa pick já foi usada no draft — escolha outra.'];
            }
        } else {
            /* A própria de 1ª rodada, a mais próxima, que ele ainda tenha.
               `original_team_id = team_id` é o que separa "a minha" de "a que
               eu comprei de alguém". */
            $st = $pdo->prepare("SELECT id, season_year FROM picks
                                  WHERE team_id = ? AND original_team_id = ? AND round = '1'
                                    AND punicao_id IS NULL
                               ORDER BY CAST(season_year AS UNSIGNED) ASC, id ASC");
            $st->execute([$teamId, $teamId]);
            $pick = null;
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $cand) {
                if (isset($usadas[(int)$cand['id']])) continue;
                $pick = $cand;
                break;
            }
        }

        if (!$pick) {
            /* Não tem a própria agora. O edital manda esperar, não pegar a de
               terceiros — então a punição fica registrada e pendente, e é
               cobrada quando ele voltar a ter (punicaoCobrarPicksPendentes). */
            return ['ok' => false, 'pick_id' => null, 'ano' => null,
                    'motivo' => 'O time não tem a própria pick de 1ª rodada. A perda fica pendente '
                              . 'e será cobrada na próxima temporada em que ele voltar a ter (art. 73 / art. 46).'];
        }

        $pdo->prepare('UPDATE picks SET punicao_id = ? WHERE id = ?')->execute([$punicaoId, (int)$pick['id']]);
        return ['ok' => true, 'pick_id' => (int)$pick['id'], 'ano' => (int)$pick['season_year'], 'motivo' => ''];
    } catch (Throwable $e) {
        error_log('[punicoes] perder pick: ' . $e->getMessage());
        return ['ok' => false, 'pick_id' => null, 'ano' => null, 'motivo' => 'erro ao marcar a pick'];
    }
}

/**
 * CICLO SEM TROCA: gasta todas as trocas que o time ainda tinha no ciclo.
 *
 * O limite por ciclo é `league_settings.max_trades` e o gasto é
 * `teams.trades_used` — a mesma dupla que a tela de Trades usa pra dizer
 * "3/10". Pôr o gasto no limite deixa o time em 10/10: ele vê o motivo no
 * lugar onde ia tentar trocar, e a pena morre sozinha quando o ciclo vira,
 * porque a virada zera o contador (trades.php).
 *
 * Devolve quantas trocas foram tiradas, pro histórico poder desfazer.
 */
function punicaoZerarTrocasDoCiclo(PDO $pdo, int $teamId): array
{
    try {
        $st = $pdo->prepare('SELECT t.trades_used, COALESCE(ls.max_trades, 10) AS maximo
                               FROM teams t
                          LEFT JOIN league_settings ls ON ls.league = t.league
                              WHERE t.id = ?');
        $st->execute([$teamId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['ok' => false, 'tiradas' => 0, 'motivo' => 'time não encontrado'];

        $usadas = (int)($r['trades_used'] ?? 0);
        $maximo = (int)$r['maximo'];
        // Já sem trocas: não é erro, e não há o que tirar. Dizer isso evita
        // que o revert depois devolva trocas que a punição não tirou.
        $tiradas = max(0, $maximo - $usadas);
        if ($tiradas === 0) return ['ok' => true, 'tiradas' => 0, 'motivo' => 'o time já estava sem trocas no ciclo'];

        $pdo->prepare('UPDATE teams SET trades_used = ? WHERE id = ?')->execute([$maximo, $teamId]);
        return ['ok' => true, 'tiradas' => $tiradas, 'motivo' => ''];
    } catch (Throwable $e) {
        error_log('[punicoes] zerar trocas do ciclo: ' . $e->getMessage());
        return ['ok' => false, 'tiradas' => 0, 'motivo' => 'erro ao zerar as trocas do ciclo'];
    }
}

/**
 * Devolve as trocas que o "ciclo sem troca" tirou.
 *
 * Só o que ELA tirou, nunca o limite inteiro: o time podia já ter gasto
 * trocas antes da punição, e devolver tudo daria troca de graça.
 */
function punicaoDevolverTrocasDoCiclo(PDO $pdo, int $teamId, int $tiradas): void
{
    if ($tiradas <= 0) return;
    try {
        $pdo->prepare('UPDATE teams SET trades_used = GREATEST(0, COALESCE(trades_used,0) - ?) WHERE id = ?')
            ->execute([$tiradas, $teamId]);
    } catch (Throwable $e) {
        error_log('[punicoes] devolver trocas do ciclo: ' . $e->getMessage());
    }
}

/**
 * A PENA FOI CUMPRIDA? ENTÃO BAIXA.
 *
 * `ja_cumprida` nunca era posto por ninguém: só o admin marcava, na hora de
 * cadastrar, quando a pena tinha sido paga fora do sistema. Depois disso a
 * punição ficava aberta pra sempre — o time seguia na lista de efeitos ativos
 * cumprindo uma pena que já tinha pago, e punicaoCobrarPicksPendentes,
 * quando for ligada, voltaria a cobrar de quem não devia mais nada.
 *
 * ── SÓ BAIXA SE NÃO SOBROU NADA CORRENDO ─────────────────────────────
 *
 * Uma punição pode ter mais de um efeito, e o edital dá penas mistas: perde a
 * pick E fica um ciclo sem trocar. Baixar a punição inteira porque a pick foi
 * paga soltaria o trade ban antes da hora, que é perdão, não correção.
 *
 * O que segura são os efeitos que o SISTEMA aplica e que CORREM NO TEMPO
 * (modo 'aplica' + duração 'periodo'). Os de 'registra' — teto de minutos,
 * leilão compulsório, suspensão de canais — nunca foram executados aqui: ficam
 * no papel pra organização cumprir, e esperar por eles deixaria a punição
 * aberta pra sempre esperando um sinal que nunca chega.
 */
function punicaoBaixarSeNadaSobrou(PDO $pdo, int $punicaoId): bool
{
    if (!punicaoGarantirEsquema($pdo)) return false;
    try {
        $st = $pdo->prepare('SELECT tp.id, tp.team_id, tp.efeitos_json, tp.vigencia,
                                    tp.vigencia_desde, tp.vigencia_ate, t.league
                               FROM team_punishments tp
                               JOIN teams t ON t.id = tp.team_id
                              WHERE tp.id = ? AND tp.reverted_at IS NULL AND tp.ja_cumprida = 0');
        $st->execute([$punicaoId]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) return false;

        $m = punicaoMomentoDaLiga($pdo, (string)$p['league']);
        foreach ((array)json_decode((string)$p['efeitos_json'], true) as $e) {
            if (!is_array($e)) continue;
            $info = punicaoEfeitoInfo((string)($e['efeito'] ?? ''));
            if (!$info || $info['modo'] !== 'aplica' || $info['duracao'] !== 'periodo') continue;

            $vig   = $e['vigencia'] ?? $p['vigencia'];
            $ate   = array_key_exists('ate', $e) ? $e['ate'] : $p['vigencia_ate'];
            $desde = array_key_exists('desde', $e) ? $e['desde'] : $p['vigencia_desde'];
            if (punicaoVigente($vig, $ate === null ? null : (int)$ate,
                               $m['temporada'], $m['ciclo'], $desde === null ? null : (int)$desde)) {
                return false;   // ainda tem pena correndo: a punição continua de pé
            }
        }

        $pdo->prepare('UPDATE team_punishments SET ja_cumprida = 1 WHERE id = ?')->execute([$punicaoId]);
        return true;
    } catch (Throwable $e) {
        error_log('[punicoes] baixar punição ' . $punicaoId . ': ' . $e->getMessage());
        return false;
    }
}

/**
 * AS PENAS DE PICK QUE ESTE DRAFT ACABOU DE CUMPRIR.
 *
 * Roda quando a sessão encerra. A vaga punida passou sem ninguém escolher
 * nela: a pena foi paga, e é este o único momento em que dá pra afirmar isso
 * — antes do fim, o draft ainda pode ser desfeito ou a punição revertida.
 *
 * VAGA COM JOGADOR ESCOLHIDO NÃO CONTA. Se a punição caiu depois de o time já
 * ter usado a vaga, ele escolheu e a pena não foi cumprida ali.
 *
 * A ponte entre a vaga e a punição é (rodada, time de origem) + o ano da
 * classe — a mesma que draftMarcarVagasPunidas usa no caminho de ida, e pela
 * mesma razão: a vaga não guarda o id da pick.
 */
function punicaoBaixarPicksCumpridas(PDO $pdo, int $draftSessionId): int
{
    if (!punicaoGarantirEsquema($pdo)) return 0;
    try {
        require_once __DIR__ . '/draft_swaps.php';   // draftAnoDasPicks

        $st = $pdo->prepare('SELECT season_id FROM draft_sessions WHERE id = ?');
        $st->execute([$draftSessionId]);
        $seasonId = (int)($st->fetchColumn() ?: 0);
        if (!$seasonId) return 0;

        $ano = draftAnoDasPicks($pdo, $seasonId);
        if ($ano <= 0) return 0;

        $st = $pdo->prepare('SELECT DISTINCT round, original_team_id FROM draft_order
                              WHERE draft_session_id = ? AND COALESCE(punida,0) = 1
                                AND picked_player_id IS NULL');
        $st->execute([$draftSessionId]);
        $vagas = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$vagas) return 0;

        $achar = $pdo->prepare("SELECT punicao_id FROM picks
                                 WHERE round = ? AND original_team_id = ?
                                   AND CAST(season_year AS UNSIGNED) = ?
                                   AND punicao_id IS NOT NULL");
        $baixadas = [];
        foreach ($vagas as $v) {
            $achar->execute([(string)$v['round'], (int)$v['original_team_id'], $ano]);
            foreach ($achar->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                if (isset($baixadas[(int)$pid])) continue;
                if (punicaoBaixarSeNadaSobrou($pdo, (int)$pid)) $baixadas[(int)$pid] = true;
            }
        }
        return count($baixadas);
    } catch (Throwable $e) {
        error_log('[punicoes] baixar picks cumpridas do draft ' . $draftSessionId . ': ' . $e->getMessage());
        return 0;
    }
}

/** Devolve a pick quando a punição é revertida. */
function punicaoDevolverPicks(PDO $pdo, int $punicaoId): int
{
    if (!punicaoGarantirEsquema($pdo)) return 0;
    try {
        $st = $pdo->prepare('UPDATE picks SET punicao_id = NULL WHERE punicao_id = ?');
        $st->execute([$punicaoId]);
        return $st->rowCount();
    } catch (Throwable $e) {
        error_log('[punicoes] devolver pick: ' . $e->getMessage());
        return 0;
    }
}

/**
 * As perdas que ficaram esperando o time voltar a ter a própria pick.
 *
 * Roda quando o quadro de picks muda (virada de temporada, fim de draft). Sem
 * isto, a pena de quem já tinha negociado a própria some sozinha — que é
 * exatamente o que o edital não quer: ele manda transferir, não perdoar.
 */
function punicaoCobrarPicksPendentes(PDO $pdo, ?string $league = null): int
{
    if (!punicaoGarantirEsquema($pdo)) return 0;
    try {
        $sql = "SELECT tp.id, tp.team_id FROM team_punishments tp
                  JOIN teams t ON t.id = tp.team_id
                 WHERE tp.reverted_at IS NULL
                   /* Pena já cumprida não fica esperando pick: ela não é
                      pra ser cobrada, senão a cobrança pendente furaria o
                      'já cumpriu' na primeira virada de temporada. */
                   AND tp.ja_cumprida = 0
                   AND tp.efeitos_json LIKE '%PERDA_PICK_1R%'
                   AND NOT EXISTS (SELECT 1 FROM picks p WHERE p.punicao_id = tp.id)";
        $par = [];
        if ($league) { $sql .= ' AND t.league = ?'; $par[] = strtoupper(trim($league)); }

        $st = $pdo->prepare($sql);
        $st->execute($par);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $r = punicaoPerderPick($pdo, (int)$p['team_id'], (int)$p['id']);
            if ($r['ok']) {
                error_log("[punicoes] pendente cobrada: punição {$p['id']}, pick {$r['pick_id']} ({$r['ano']})");
                $n++;
            }
        }
        return $n;
    } catch (Throwable $e) {
        error_log('[punicoes] cobrar pendentes: ' . $e->getMessage());
        return 0;
    }
}

/** Esta pick está perdida por punição? (a Trade Machine pergunta) */
function punicaoPickPerdida(PDO $pdo, int $pickId): bool
{
    if ($pickId <= 0) return false;
    try {
        if ($pdo->query("SHOW COLUMNS FROM picks LIKE 'punicao_id'")->rowCount() === 0) return false;
        $st = $pdo->prepare('SELECT punicao_id FROM picks WHERE id = ?');
        $st->execute([$pickId]);
        return (int)($st->fetchColumn() ?: 0) > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * AS PUNIÇÕES DE ANTES DO MOTOR, traduzidas para o formato novo.
 *
 * Elas gravavam o efeito em colunas de `teams` (ban_trades_until_cycle e
 * irmãs) e a duração na régua velha, aquela que confundia temporada com
 * ciclo. Enquanto existissem dois caminhos de leitura, o bug continuaria vivo
 * num deles — então elas são convertidas uma vez e o caminho antigo sai.
 *
 * A conversão é conservadora de propósito: `season_scope` antigo vira CICLO,
 * que é o que o sistema REALMENTE cumpria, não o que o rótulo prometia.
 * Encurtar a pena de alguém sem o admin mandar seria decidir por ele.
 *
 * Roda uma vez só (app_flags). Punição já revertida não é convertida: não há
 * o que cumprir.
 */
function punicaoMigrarLegado(PDO $pdo): int
{
    if (!punicaoGarantirEsquema($pdo)) return 0;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS app_flags (
            flag VARCHAR(100) PRIMARY KEY,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $st = $pdo->prepare('SELECT 1 FROM app_flags WHERE flag = ?');
        $st->execute(['punicoes_motor_2026_09']);
        if ($st->fetchColumn()) return 0;

        $de = [
            'BAN_TRADES'          => 'BAN_TRADES',
            'BAN_TRADES_PICKS'    => 'BAN_TRADES_PICKS',
            'BAN_FREE_AGENCY'     => 'BAN_FREE_AGENCY',
            'ROTACAO_AUTOMATICA'  => 'ROTACAO_AUTOMATICA',
            'PERDA_PICK_1R'       => 'PERDA_PICK_1R',
            'PERDA_PICK_ESPECIFICA' => 'PERDA_PICK_ESPECIFICA',
            'AVISO_FORMAL'        => 'ADVERTENCIA',
        ];
        $tipos = "'" . implode("','", array_keys($de)) . "'";
        $linhas = $pdo->query("SELECT id, team_id, type, effect_type, ban_until_cycle
                                 FROM team_punishments
                                WHERE reverted_at IS NULL AND efeitos_json IS NULL
                                  AND COALESCE(effect_type, type) IN ({$tipos})")
                      ->fetchAll(PDO::FETCH_ASSOC);

        $up = $pdo->prepare('UPDATE team_punishments
                                SET efeitos_json = ?, vigencia = ?, vigencia_desde = ?, vigencia_ate = ?
                              WHERE id = ?');
        $n = 0;
        foreach ($linhas as $l) {
            $efeito = $de[strtoupper((string)($l['effect_type'] ?: $l['type']))] ?? null;
            if (!$efeito) continue;

            $periodo = (PUNICAO_EFEITOS[$efeito]['duracao'] ?? 'evento') === 'periodo';
            $ate = $periodo ? (int)($l['ban_until_cycle'] ?? 0) : 0;
            $vig = ($periodo && $ate > 0) ? 'CICLO' : 'EVENTO';
            $ate = $vig === 'CICLO' ? $ate : null;

            $up->execute([
                json_encode([['efeito' => $efeito, 'vigencia' => $vig, 'desde' => null, 'ate' => $ate]], JSON_UNESCAPED_UNICODE),
                $vig, null, $ate, (int)$l['id'],
            ]);
            $n++;
        }

        $pdo->prepare('INSERT IGNORE INTO app_flags (flag) VALUES (?)')->execute(['punicoes_motor_2026_09']);
        if ($n) error_log("[punicoes] legado convertido: {$n} punição(ões)");
        return $n;
    } catch (Throwable $e) {
        error_log('[punicoes] migrar legado: ' . $e->getMessage());
        return 0;
    }
}

/** O quadro de uma liga, do jeito que a tela precisa. */
function punicaoQuadroDaLiga(PDO $pdo, string $league): array
{
    if (!punicaoGarantirEsquema($pdo)) return [];
    $league = strtoupper(trim($league));
    punicaoSemearQuadro($pdo, $league);
    try {
        $st = $pdo->prepare('SELECT id, codigo, titulo, artigo, ordem, ativa
                               FROM punicao_infracoes WHERE league = ? ORDER BY ordem, codigo');
        $st->execute([$league]);
        $infracoes = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$infracoes) return [];

        $ids = array_column($infracoes, 'id');
        $in = implode(',', array_map('intval', $ids));
        $degraus = $pdo->query("SELECT infracao_id, ocorrencia, efeitos FROM punicao_degraus
                                 WHERE infracao_id IN ({$in}) ORDER BY ocorrencia")->fetchAll(PDO::FETCH_ASSOC);

        $porInfracao = [];
        foreach ($degraus as $d) {
            $porInfracao[(int)$d['infracao_id']][] = [
                'ocorrencia' => (int)$d['ocorrencia'],
                'efeitos'    => json_decode((string)$d['efeitos'], true) ?: [],
            ];
        }
        foreach ($infracoes as &$i) {
            $i['id'] = (int)$i['id'];
            $i['ativa'] = (int)$i['ativa'];
            $i['degraus'] = $porInfracao[$i['id']] ?? [];
        }
        return $infracoes;
    } catch (Throwable $e) {
        error_log('[punicoes] quadro: ' . $e->getMessage());
        return [];
    }
}

/** "Perde a própria pick de 1ª rodada + fica sem trocar até o fim do ciclo 3" */
function punicaoEfeitosTexto(array $efeitos, int $temporada = 0, int $ciclo = 0): string
{
    $partes = [];
    foreach ($efeitos as $e) {
        $nome = strtoupper(trim((string)($e['efeito'] ?? '')));
        $info = PUNICAO_EFEITOS[$nome] ?? null;
        if (!$info) continue;
        $txt = $info['label'];
        if (isset($e['valor'])) $txt .= ' (' . (int)$e['valor'] . ')';
        if (!empty($e['duracao']) && $temporada > 0) {
            $v = punicaoVigenciaDe((string)$e['duracao'], $temporada, $ciclo);
            $txt .= ' — ' . punicaoVigenciaTexto($v['vigencia'], $v['ate'], $v['desde'], $temporada, $ciclo);
        }
        $partes[] = $txt;
    }
    return $partes ? implode(' + ', $partes) : 'Sem efeito automático';
}

/**
 * RECUO NO DRAFT: o time desce N posições na 1ª rodada.
 *
 * Até 09/12/2026 este efeito era uma etiqueta: `RECUO_PICKS` estava no
 * catálogo, o cadastro gravava certo no `efeitos_json` e **nenhum arquivo do
 * projeto o aplicava**. A queda era feita na mão, direto na `draft_order`, e
 * já tinha acontecido três vezes.
 *
 * O que esta função faz é exatamente o que a mão fazia, com as regras que o
 * Marcos firmou nesses precedentes:
 *
 *   - **Só a 1ª rodada.** A 2ª nunca é tocada.
 *   - **Os times do meio sobem uma posição cada** — ninguém some da ordem.
 *   - **A nota vai em `draft_order.notes`**, que a tela mostra com alerta.
 *   - **`punida` NÃO se toca.** Aquela coluna quer dizer PERDEU A VAGA; marcar
 *     numa queda de posição faria o time perder a pick inteira. É o pior erro
 *     possível aqui, e os dois sentidos se confundem no nome da coluna.
 *   - **Não castiga quem comprou a pick.** Se a vaga já é de outro
 *     (`team_id != original_team_id`), a pena não cai nela — foi o caso do
 *     Mesa Perfects na RISE, cuja pick já era do City Blitz.
 *   - **`loteria_ordem_travada` não se mexe**: é o retrato do que a urna
 *     sorteou, para auditoria.
 *
 * `draft_order` tem índice único em (draft_session_id, round, pick_position),
 * então reordenar exige dois passos: as linhas afetadas vão para +100 e só
 * depois caem nas posições finais.
 *
 * @return array ok, de, para, motivo
 */
function punicaoRecuarNoDraft(PDO $pdo, int $teamId, int $posicoes,
                              ?int $draftSessionId = null, ?int $punicaoId = null): array
{
    $falha = fn(string $m) => ['ok' => false, 'de' => null, 'para' => null, 'motivo' => $m];

    $posicoes = (int)$posicoes;
    if ($posicoes <= 0) return $falha('Quantas posições? O recuo precisa de um número maior que zero.');

    try {
        $st = $pdo->prepare('SELECT league FROM teams WHERE id = ?');
        $st->execute([$teamId]);
        $league = strtoupper((string)($st->fetchColumn() ?: ''));
        if ($league === '') return $falha('Time não encontrado.');

        /* O draft em que a pena cai: o que está aberto na liga. Fechado não
           se mexe — a ordem dele já virou história. */
        if ($draftSessionId === null) {
            $st = $pdo->prepare("SELECT id FROM draft_sessions
                                  WHERE league = ? AND status IN ('setup','in_progress')
                               ORDER BY id DESC LIMIT 1");
            $st->execute([$league]);
            $draftSessionId = (int)($st->fetchColumn() ?: 0) ?: null;
        }
        if (!$draftSessionId) {
            return $falha('A liga não tem draft aberto agora. A punição fica registrada e o recuo '
                        . 'é aplicado sozinho quando a ordem do próximo draft for montada.');
        }

        // A vaga dele na 1ª rodada, e só se ainda for DELE.
        $st = $pdo->prepare("SELECT id, pick_position, picked_player_id, notes
                               FROM draft_order
                              WHERE draft_session_id = ? AND round = 1
                                AND team_id = ? AND original_team_id = ?
                           ORDER BY pick_position ASC LIMIT 1");
        $st->execute([$draftSessionId, $teamId, $teamId]);
        $vaga = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$vaga) {
            return $falha('O time não tem vaga própria na 1ª rodada deste draft — a pick dele já é de '
                        . 'outro, e rebaixá-la castigaria quem a comprou.');
        }
        if (!empty($vaga['picked_player_id'])) {
            return $falha('Ele já escolheu nesta vaga. Recuar agora não pune nada.');
        }

        $de = (int)$vaga['pick_position'];

        $st = $pdo->prepare('SELECT COALESCE(MAX(pick_position),0) FROM draft_order
                              WHERE draft_session_id = ? AND round = 1');
        $st->execute([$draftSessionId]);
        $ultima = (int)$st->fetchColumn();

        $para = min($de + $posicoes, $ultima);
        if ($para <= $de) {
            return $falha('Ele já está na última posição da 1ª rodada — não há para onde descer.');
        }

        /* Ninguém no trecho pode ter escolhido. Com o draft rodando, mexer na
           ordem depois de uma escolha feita desencontra quem já passou. */
        $st = $pdo->prepare('SELECT COUNT(*) FROM draft_order
                              WHERE draft_session_id = ? AND round = 1
                                AND pick_position BETWEEN ? AND ? AND picked_player_id IS NOT NULL');
        $st->execute([$draftSessionId, $de, $para]);
        if ((int)$st->fetchColumn() > 0) {
            return $falha('O draft já passou por alguma dessas posições. Aplique o recuo no próximo draft.');
        }

        $minhaTransacao = !$pdo->inTransaction();
        if ($minhaTransacao) $pdo->beginTransaction();

        // Passo 1: tira o trecho do caminho (o índice único não perdoa).
        $pdo->prepare('UPDATE draft_order SET pick_position = pick_position + 100
                        WHERE draft_session_id = ? AND round = 1 AND pick_position BETWEEN ? AND ?')
            ->execute([$draftSessionId, $de, $para]);

        // Passo 2: os do meio sobem uma casa cada.
        $pdo->prepare('UPDATE draft_order SET pick_position = pick_position - 101
                        WHERE draft_session_id = ? AND round = 1 AND pick_position BETWEEN ? AND ?')
            ->execute([$draftSessionId, $de + 101, $para + 100]);

        // Passo 3: o punido assume a posição de baixo, com o carimbo.
        $nota = 'PUNIDO ' . "\u{2212}" . $posicoes . ' POSIÇÕES';
        $pdo->prepare('UPDATE draft_order SET pick_position = ?, notes = ? WHERE id = ?')
            ->execute([$para, $nota, (int)$vaga['id']]);

        /* A pena foi paga: baixa na punição. Sem isto ela continuava de pé e o
           time corria o risco de cair o dobro pela mesma falta — foi o que
           aconteceu com o Nuggets, que tinha duas de −5 e uma já cumprida. */
        if ($punicaoId) {
            try {
                $pdo->prepare('UPDATE team_punishments SET ja_cumprida = 1 WHERE id = ?')->execute([$punicaoId]);
            } catch (Throwable $e) {
                error_log('[punicoes] baixar recuo cumprido: ' . $e->getMessage());
            }
        }

        if ($minhaTransacao) $pdo->commit();
        return ['ok' => true, 'de' => $de, 'para' => $para, 'motivo' => ''];
    } catch (Throwable $e) {
        if (isset($minhaTransacao) && $minhaTransacao && $pdo->inTransaction()) $pdo->rollBack();
        error_log('[punicoes] recuar no draft: ' . $e->getMessage());
        return $falha('Erro ao reordenar o draft: ' . $e->getMessage());
    }
}

/**
 * Cobra os recuos pendentes da liga na ordem deste draft.
 *
 * Chamada quando o draft COMEÇA: ali a ordem está fechada e ninguém escolheu
 * ainda, que é a única janela em que dá pra reordenar sem desencontrar quem
 * já passou. É o que faz a punição valer mesmo quando foi aplicada semanas
 * antes de existir draft.
 *
 * Quem não pôde ser recuado (pick já vendida, sem vaga própria) continua
 * pendente, sem baixa — a pena não se perde, espera o próximo draft.
 *
 * @return array<int,array> team_id => resultado de punicaoRecuarNoDraft
 */
function punicaoAplicarRecuosPendentes(PDO $pdo, string $league, int $draftSessionId): array
{
    $saida = [];
    if (!punicaoGarantirEsquema($pdo)) return $saida;

    try {
        $st = $pdo->prepare("SELECT DISTINCT tp.team_id
                               FROM team_punishments tp
                               JOIN teams t ON t.id = tp.team_id
                              WHERE t.league = ?
                                AND tp.reverted_at IS NULL
                                AND tp.ja_cumprida = 0
                                AND tp.efeitos_json LIKE '%RECUO_PICKS%'
                           ORDER BY tp.team_id");
        $st->execute([strtoupper($league)]);

        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $teamId) {
            $teamId = (int)$teamId;
            /* Pena de evento: quem diz que ainda deve é `ja_cumprida = 0`,
               não a vigência — evento nunca é "vigente".
               @see punicaoEventosPendentes */
            foreach (punicaoEventosPendentes($pdo, $teamId, 'RECUO_PICKS') as $p) {
                $n = (int)$p['valor'];
                if ($n <= 0) continue;

                $r = punicaoRecuarNoDraft($pdo, $teamId, $n, $draftSessionId, (int)$p['punicao_id']);
                $saida[$teamId] = $r;
                error_log('[punicoes] recuo no draft ' . $draftSessionId . ' time=' . $teamId
                          . ' -' . $n . ' => ' . ($r['ok'] ? 'aplicado' : $r['motivo']));

                /* Uma de cada vez: a segunda pena cai no próximo draft. Duas
                   quedas na mesma ordem embaralhariam o trecho que a primeira
                   acabou de reorganizar. */
                if ($r['ok']) break;
            }
        }
    } catch (Throwable $e) {
        error_log('[punicoes] recuos pendentes: ' . $e->getMessage());
    }
    return $saida;
}

/**
 * OS DDLs QUE OS EFEITOS PRECISAM, rodados ANTES da transação.
 *
 * Chamar isto antes de `beginTransaction` não é capricho: `trRevExecutar`
 * garante a tabela do diário com um CREATE TABLE, e no MySQL todo DDL dá
 * commit implícito — mesmo quando não altera nada. Rodando de dentro da
 * transação, ela acabaria no meio e o `commit()` do fim estouraria "There is
 * no active transaction", com a punição meio gravada. Já aconteceu no
 * finalizar edição (09/12/2026); aqui o erro seria pior, porque o efeito que
 * sobra é uma troca anulada pela metade.
 */
function punicaoPrepararEsquemaDosEfeitos(PDO $pdo, array $efeitos): void
{
    foreach ($efeitos as $e) {
        if (strtoupper((string)($e['efeito'] ?? '')) === 'ANULACAO_TRADE') {
            require_once __DIR__ . '/trade_revert.php';
            trRevLogTabela($pdo);
            break;
        }
    }
}

/**
 * CUMPRE OS EFEITOS DE UMA PUNIÇÃO — a régua única.
 *
 * Nasceu de um loop que morava só dentro da ação 'aplicar' de
 * api/punicoes.php. Com a central mandando punição direta (sem passar pelo
 * quadro do edital), duas cópias do mesmo loop iam divergir na primeira
 * pressa — e divergir aqui quer dizer uma tela cobrar a pena e a outra só
 * fingir que cobrou.
 *
 * `$efeitos` entra por referência porque duas penas descobrem o próprio valor
 * na hora de cumprir: CICLO_SEM_TROCA só sabe quantas trocas tirou depois de
 * tirar, e o revert precisa devolver exatamente isso.
 *
 * O que corre no tempo (bans, rotação) não aparece aqui: nada a cumprir no
 * ato, quem lê é `punicaoEfeitosAtivos` na hora que o time tenta agir.
 *
 * @return array{avisos: string[], regravar: bool}
 */
function punicaoExecutarEfeitos(PDO $pdo, int $teamId, int $punicaoId, array &$efeitos): array
{
    $avisos   = [];
    $regravar = false;

    foreach ($efeitos as $i => $e) {
        $nome = strtoupper((string)($e['efeito'] ?? ''));

        if ($nome === 'PERDA_PICK_1R' || $nome === 'PERDA_PICK_ESPECIFICA') {
            $r = punicaoPerderPick($pdo, $teamId, $punicaoId, isset($e['pick_id']) ? (int)$e['pick_id'] : null);
            if (!$r['ok']) $avisos[] = $r['motivo'];
        }

        /* AS DUAS MOEDAS DO GM (09/12/2026).
           Antes as duas penas faziam `UPDATE teams SET moedas = 0`, e
           `teams.moedas` não é nem uma coisa nem outra: o que o GM gasta no
           Games é games_usuarios.pontos, e o que ele junta na liga é
           games_usuarios.fba_points. A pena ia pro histórico e o saldo dele
           não mudava.
           Sem valor = leva tudo. Com valor = desconta até o piso de zero:
           ninguém fica devendo moeda. O saldo é do USUÁRIO, não da franquia,
           então time sem dono não tem de quem cobrar. */
        if ($nome === 'PERDA_MOEDAS' || $nome === 'MULTA_MOEDAS') {
            $coluna = $nome === 'PERDA_MOEDAS' ? 'pontos' : 'fba_points';
            $comoChama = $nome === 'PERDA_MOEDAS' ? 'moedas' : 'FBA Points';
            $uid = (int)($pdo->query('SELECT COALESCE(user_id, 0) FROM teams WHERE id = ' . $teamId)->fetchColumn() ?: 0);
            if (!$uid) {
                $avisos[] = 'Este time não tem GM no momento: não há de quem tirar ' . $comoChama . '.';
            } else {
                $pdo->prepare('INSERT IGNORE INTO games_usuarios (id, pontos) VALUES (?, 0)')->execute([$uid]);
                $antes = (int)($pdo->query("SELECT COALESCE({$coluna}, 0) FROM games_usuarios WHERE id = {$uid}")->fetchColumn() ?: 0);
                $pedido = (int)($e['valor'] ?? 0);
                $tirar  = $pedido > 0 ? min($pedido, $antes) : $antes;

                if ($tirar <= 0) {
                    $avisos[] = 'O GM já estava sem ' . $comoChama . ': não havia o que tirar.';
                } else {
                    $pdo->prepare("UPDATE games_usuarios SET {$coluna} = GREATEST(0, COALESCE({$coluna}, 0) - ?) WHERE id = ?")
                        ->execute([$tirar, $uid]);
                    if ($pedido > 0 && $tirar < $pedido) {
                        $avisos[] = 'O GM só tinha ' . $tirar . ' ' . $comoChama . ' — foi o que deu pra tirar, '
                                  . 'dos ' . $pedido . ' da pena.';
                    } else {
                        $avisos[] = $tirar . ' ' . $comoChama . ' tirados' . ($pedido > 0 ? '' : ' (o saldo inteiro)') . '.';
                    }
                    /* Grava o que REALMENTE saiu: é por esse número que a
                       reversão devolve, e "tudo" não diz quanto era. */
                    $efeitos[$i]['valor'] = $tirar;
                    $regravar = true;
                }
            }
        }

        if ($nome === 'CICLO_SEM_TROCA') {
            $r = punicaoZerarTrocasDoCiclo($pdo, $teamId);
            if (!$r['ok'] || $r['motivo']) $avisos[] = $r['motivo'];
            $efeitos[$i]['valor'] = $r['tiradas'];
            $regravar = true;
        }

        /* RECUO NO DRAFT: cai agora se a liga tem draft aberto. Se não tem,
           NÃO é erro — fica pendente e `start_draft` cobra quando a ordem do
           próximo estiver montada. O aviso existe pro admin saber qual dos
           dois aconteceu. */
        if ($nome === 'RECUO_PICKS') {
            $n = (int)($e['valor'] ?? 0);
            $r = punicaoRecuarNoDraft($pdo, $teamId, $n, null, $punicaoId);
            $avisos[] = $r['ok']
                ? "Recuo aplicado no draft: da posição {$r['de']} para a {$r['para']}."
                : $r['motivo'];
        }

        /* TROCA ANULADA: desfaz a troca apontada pelo admin, com a cascata
           que o motor já sabe calcular (as trocas que dependiam dela caem
           junto). `devolverBase = false`: a troca anulada por punição CONTA
           no saldo do time — ele gastou a vaga e ainda levou a pena. */
        if ($nome === 'ANULACAO_TRADE') {
            $tradeId = (int)($e['trade_id'] ?? 0);
            if ($tradeId <= 0) {
                $avisos[] = 'Troca anulada: nenhuma troca foi apontada, então nada foi desfeito.';
            } else {
                require_once __DIR__ . '/trade_revert.php';
                $tipo = ((string)($e['trade_tipo'] ?? '')) === 'multi' ? 'multi' : 'simples';
                $r = trRevExecutar($pdo, $tipo, $tradeId, false, 'punição #' . $punicaoId);
                $avisos[] = !empty($r['ok'])
                    ? 'Troca anulada e ativos devolvidos.'
                    : 'Não deu pra anular a troca: ' . ($r['erro'] ?? 'motivo não informado');
            }
        }
    }

    return ['avisos' => $avisos, 'regravar' => $regravar];
}

/**
 * AS PENAS DE EVENTO QUE AINDA NÃO FORAM PAGAS.
 *
 * `punicaoEfeitoAtivo` não serve para elas, e isso é de propósito: evento não
 * corre no tempo, então `punicaoVigente` devolve false para todo efeito de
 * duração `evento` (perder a pick, recuar no draft, menos bolinhas). Quem
 * perguntasse por ali levaria sempre null e a pena jamais seria cobrada —
 * foi o que aconteceu na primeira versão do recuo automático, que só o teste
 * pegou.
 *
 * O que marca "ainda devo" numa pena de evento é `ja_cumprida = 0`. A baixa é
 * de quem cobra: o recuo baixa ao reordenar o draft, as odds baixam quando o
 * sorteio é travado.
 *
 * @return array<int,array{punicao_id:int,valor:int}> na ordem em que foram aplicadas
 */
function punicaoEventosPendentes(PDO $pdo, int $teamId, string $efeito): array
{
    $efeito = strtoupper(trim($efeito));
    $saida  = [];
    if (!punicaoGarantirEsquema($pdo)) return $saida;

    try {
        $st = $pdo->prepare("SELECT id, efeitos_json FROM team_punishments
                              WHERE team_id = ? AND reverted_at IS NULL AND ja_cumprida = 0
                                AND efeitos_json LIKE ?
                           ORDER BY id ASC");
        $st->execute([$teamId, '%' . $efeito . '%']);

        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $efeitos = json_decode((string)$p['efeitos_json'], true);
            if (!is_array($efeitos)) continue;
            foreach ($efeitos as $e) {
                if (strtoupper(trim((string)($e['efeito'] ?? ''))) !== $efeito) continue;
                $saida[] = ['punicao_id' => (int)$p['id'], 'valor' => (int)($e['valor'] ?? 0)];
            }
        }
    } catch (Throwable $e) {
        error_log('[punicoes] eventos pendentes: ' . $e->getMessage());
    }
    return $saida;
}

/**
 * Quantas bolinhas o time perde na loteria por punição ainda não cobrada.
 *
 * Soma, e não "fica a maior": duas penas de −2 tiram 4. Perdoar a segunda
 * seria decidir que a reincidência não custa nada, que é o oposto do que os
 * editais dizem.
 */
function punicaoBolinhasAMenos(PDO $pdo, int $teamId): int
{
    $total = 0;
    foreach (punicaoEventosPendentes($pdo, $teamId, 'REDUCAO_ODDS') as $p) {
        $total += max(0, (int)$p['valor']);
    }
    return $total;
}

/**
 * Baixa as penas de odds da liga: o sorteio aconteceu, elas foram pagas.
 *
 * Chamada de `loteriaTravarOrdem`, que é o momento em que a urna vira fato.
 * Montar a tela ou responder ao bot NÃO baixa nada — ali a urna é só uma
 * previsão, e dar baixa faria a pena sumir antes do sorteio.
 */
function punicaoBaixarOddsDaLiga(PDO $pdo, string $league): int
{
    $n = 0;
    try {
        $st = $pdo->prepare("SELECT tp.id, tp.team_id, tp.efeitos_json
                               FROM team_punishments tp
                               JOIN teams t ON t.id = tp.team_id
                              WHERE t.league = ? AND tp.reverted_at IS NULL
                                AND tp.ja_cumprida = 0
                                AND tp.efeitos_json LIKE '%REDUCAO_ODDS%'");
        $st->execute([strtoupper($league)]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $pdo->prepare('UPDATE team_punishments SET ja_cumprida = 1 WHERE id = ?')->execute([(int)$p['id']]);
            $n++;
            error_log('[punicoes] odds cobradas no sorteio: punicao #' . $p['id'] . ' time=' . $p['team_id']);
        }
    } catch (Throwable $e) {
        error_log('[punicoes] baixar odds: ' . $e->getMessage());
    }
    return $n;
}
