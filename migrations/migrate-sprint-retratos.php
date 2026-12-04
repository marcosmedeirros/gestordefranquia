<?php
/**
 * A TABELA DOS RETRATOS DE SPRINT (pedido do Marcos, 04/12/2026).
 *
 * Uma linha por time em cada sprint: nome e GM da época, pontos, temporadas
 * e posição no ranking. Quem escreve nela é o cron/retrato-sprint.php — todo
 * dia nos sprints ativos, congelando quando o sprint fecha. Esta migração só
 * cria a tabela (nova, regra da casa: nada de mexer nas que o jogo usa) e
 * roda o backfill uma vez.
 *
 * Rodar UMA vez no servidor:
 *   php migrations/migrate-sprint-retratos.php
 *   php cron/retrato-sprint.php --todos
 * E AGENDAR o cron no hPanel (a linha está no cabeçalho dele) — cron que não
 * se agenda não roda, já aconteceu nesta casa.
 */

require_once __DIR__ . '/../backend/db.php';

$pdo = db();

echo "=== sprint_retratos: a foto de cada sprint ===\n\n";

echo "1. Criando a tabela...\n";
$pdo->exec("
    CREATE TABLE IF NOT EXISTS sprint_retratos (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        sprint_id INT NOT NULL,
        league ENUM('ELITE','NEXT','RISE','ROOKIE') NOT NULL,
        sprint_number INT NOT NULL,
        team_id INT NOT NULL,
        time VARCHAR(150) NOT NULL COMMENT 'nome do time na epoca do sprint',
        user_id INT NULL COMMENT 'dono na epoca; NULL nos sprints fechados antes de 04/12/2026',
        gm VARCHAR(120) NULL,
        pontos INT NOT NULL DEFAULT 0,
        temporadas INT NOT NULL DEFAULT 0,
        posicao INT NOT NULL DEFAULT 0,
        atualizado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_sprint_time (sprint_id, team_id),
        INDEX idx_liga (league, sprint_number),
        INDEX idx_time (team_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
      COMMENT='Retrato de cada sprint, mantido por cron/retrato-sprint.php. Sprint fechado = foto congelada.'
");
echo "   ✓ sprint_retratos pronta.\n\n";

echo "Agora rode o backfill: php cron/retrato-sprint.php --todos\n";
echo "E agende o cron diário no hPanel (linha no cabeçalho do arquivo).\n";
