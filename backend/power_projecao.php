<?php
/**
 * A PROJEÇÃO DO POWER, GUARDADA — o que faltava pra comparar com o que foi.
 *
 * O power ranking é calculado na hora, a partir do elenco de agora. Isso
 * responde "quem é forte hoje" e torna impossível a pergunta seguinte: o
 * time que começou a temporada como favorito terminou onde? Quando a
 * temporada acaba, o elenco que gerou aquela projeção já não existe, e não
 * havia registro de que ela tivesse existido.
 *
 * Não dá pra recuperar as temporadas passadas: nenhum número foi gravado, e
 * recalcular com o elenco de hoje não é a projeção daquela época — seria
 * inventar um passado. A série começa vazia e enche a cada temporada nova.
 *
 * TABELA PRÓPRIA, como todo registro histórico da liga: nada aqui altera as
 * tabelas que o jogo usa.
 *
 * @see backend/power_ranking.php  a conta, que mora num lugar só
 */
require_once __DIR__ . '/power_ranking.php';

/**
 * Cria a tabela se ainda não existe.
 *
 * CHAME FORA DE TRANSAÇÃO. No MySQL um CREATE TABLE faz commit implícito
 * mesmo quando não altera nada — chamada no meio de uma transação, ela
 * fecha o que estava aberto e o commit() seguinte morre sem ter o que
 * confirmar.
 */
function powerProjecaoGarantirEsquema(PDO $pdo): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS power_projecao_temporada (
            id INT AUTO_INCREMENT PRIMARY KEY,
            league VARCHAR(20) NOT NULL,
            season_id INT NOT NULL,
            season_number INT NULL,
            team_id INT NOT NULL,
            power DECIMAL(7,2) NOT NULL DEFAULT 0,
            posicao_projetada INT NULL,
            media_ovr DECIMAL(5,2) NULL,
            teto_ovr INT NULL,
            media_idade DECIMAL(4,1) NULL,
            titulares INT NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_season_team (season_id, team_id),
            KEY idx_liga_temp (league, season_number),
            KEY idx_time (team_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return $ok = true;
    } catch (Throwable $e) {
        error_log('[power_projecao] esquema: ' . $e->getMessage());
        return $ok = false;
    }
}

/**
 * Grava a projeção de uma temporada. Idempotente: rodar duas vezes não
 * duplica nem sobrescreve — a primeira gravação é a que vale, porque é a do
 * elenco com que a temporada começou. Uma segunda, dias depois, já pegaria
 * trades feitas no meio e deixaria de ser projeção.
 *
 * @return int quantos times foram gravados (0 se já havia registro)
 */
function powerProjecaoGravar(PDO $pdo, string $league, int $seasonId, ?int $seasonNumber = null): int
{
    if (!$seasonId || !powerProjecaoGarantirEsquema($pdo)) return 0;

    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM power_projecao_temporada WHERE season_id = ?');
        $st->execute([$seasonId]);
        if ((int)$st->fetchColumn() > 0) return 0;

        $ranking = fbaPowerRanking($pdo, $league);
        if (!$ranking) return 0;

        if ($seasonNumber === null) {
            $st = $pdo->prepare('SELECT season_number FROM seasons WHERE id = ?');
            $st->execute([$seasonId]);
            $seasonNumber = (int)($st->fetchColumn() ?: 0) ?: null;
        }

        $ins = $pdo->prepare('INSERT IGNORE INTO power_projecao_temporada
                (league, season_id, season_number, team_id, power, posicao_projetada,
                 media_ovr, teto_ovr, media_idade, titulares)
                VALUES (?,?,?,?,?,?,?,?,?,?)');

        $n = 0;
        /* Os nomes vêm de fbaPowerRanking: team_id, score e posicao — já
           ordenado e numerado por ela. Renumerar aqui abriria a chance de a
           projeção guardada discordar da que a liga viu na tela. */
        foreach ($ranking as $i => $t) {
            $tid = (int)($t['team_id'] ?? 0);
            if (!$tid) continue;
            $ins->execute([
                $league, $seasonId, $seasonNumber, $tid,
                (float)($t['score'] ?? 0),
                (int)($t['posicao'] ?? ($i + 1)),
                isset($t['media_ovr'])   ? (float)$t['media_ovr']   : null,
                isset($t['teto_ovr'])    ? (int)$t['teto_ovr']      : null,
                isset($t['media_idade']) ? (float)$t['media_idade'] : null,
                isset($t['titulares'])   ? (int)$t['titulares']     : null,
            ]);
            $n += $ins->rowCount();
        }
        return $n;
    } catch (Throwable $e) {
        error_log('[power_projecao] gravar ' . $league . ' #' . $seasonId . ': ' . $e->getMessage());
        return 0;
    }
}
