<?php
/**
 * O DIÁRIO DE BORDO DOS TIMES (pedido do Marcos, 04/12/2026).
 *
 * "Os usuários são a alma da liga e tudo é muito importante ter salvo." O
 * problema: teams.league e teams.user_id são SOBRESCRITOS quando um time
 * sobe/desce de liga ou troca de dono. A trajetória passada de liga até dá
 * pra reconstruir por team_season_points, e parte das trocas de dono está em
 * team_gm_historico — mas só as que passaram pelo fluxo que grava. O que
 * mudar por fora (SQL na mão, código novo que esqueça de registrar) se perde.
 *
 * A partir daqui, QUALQUER mudança de liga, dono, cidade ou nome de um time
 * vira linha em teams_historico, gravada por trigger no próprio banco — o
 * mesmo desenho do games_moedas_log, pelo mesmo motivo: trigger pega todos os
 * caminhos, os de hoje e os que ainda vão ser escritos.
 *
 * REGRA DA CASA (dele, 04/12): registro histórico mora SEMPRE em tabela nova.
 * Nada aqui altera as tabelas que o jogo usa; os triggers só LEEM teams.
 *
 * Sem marco zero: o estado atual já mora em teams, e estado atual + log de
 * mudanças (de → para, quando) reconstrói a linha do tempo inteira.
 *
 * Rodar UMA vez no servidor: php migrations/migrate-teams-historico.php
 * Rodar de novo não duplica nada.
 */

require_once __DIR__ . '/../backend/db.php';

$pdo = db();

echo "=== teams_historico: o diário de bordo dos times ===\n\n";

echo "1. Criando a tabela...\n";
$pdo->exec("
    CREATE TABLE IF NOT EXISTS teams_historico (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        team_id INT NOT NULL,
        campo ENUM('league','user_id','city','name') NOT NULL,
        de VARCHAR(150) NULL,
        para VARCHAR(150) NULL,
        criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_time (team_id, campo, criado_em),
        INDEX idx_quando (criado_em)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
      COMMENT='Toda mudanca de liga, dono, cidade ou nome de um time, por trigger. Antes de 04/12/2026: liga via team_season_points, dono (parcial) via team_gm_historico.'
");
echo "   ✓ teams_historico pronta.\n\n";

/* Um trigger por campo, corpo de comando único (sem BEGIN/END, sem
   DELIMITER — passa inteiro pelo PDO). FROM DUAL + WHERE = só grava
   quando o campo de fato mudou. */
$campos = [
    'league'  => "COALESCE(OLD.league,'')  <> COALESCE(NEW.league,'')",
    'user_id' => "COALESCE(OLD.user_id,0)  <> COALESCE(NEW.user_id,0)",
    'city'    => "COALESCE(OLD.city,'')    <> COALESCE(NEW.city,'')",
    'name'    => "COALESCE(OLD.name,'')    <> COALESCE(NEW.name,'')",
];
$n = 1;
foreach ($campos as $campo => $cond) {
    $n++;
    echo "$n. Trigger do $campo...\n";
    $pdo->exec("DROP TRIGGER IF EXISTS teams_historico_$campo");
    $pdo->exec("
        CREATE TRIGGER teams_historico_$campo
        AFTER UPDATE ON teams FOR EACH ROW
        INSERT INTO teams_historico (team_id, campo, de, para)
        SELECT NEW.id, '$campo', OLD.$campo, NEW.$campo
          FROM DUAL
         WHERE $cond
    ");
    echo "   ✓ teams_historico_$campo armado.\n\n";
}

echo "=== Pronto. Liga, dono, cidade e nome: nada mais muda sem deixar rastro. ===\n";
echo "A trajetória de um time = valor atual em teams + as linhas daqui, de trás\n";
echo "pra frente. A progressão de ligas ANTES de hoje sai de team_season_points.\n";
