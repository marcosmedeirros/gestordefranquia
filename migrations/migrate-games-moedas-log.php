<?php
/**
 * O LEDGER DAS MOEDAS DO GAMES (pedido do Marcos, 04/12/2026).
 *
 * O problema que isto resolve: games_usuarios.pontos e .fba_points são SALDO
 * — o código soma e subtrai nas mesmas colunas — e não existia nenhum log.
 * A retrospectiva quis mostrar "total de moedas do ano" e não pôde: somando
 * o que cada jogo credita, sobrava menos da metade do saldo real. A partir
 * desta migração, TODA mudança nas duas colunas vira uma linha em
 * games_moedas_log, gravada por trigger no próprio banco.
 *
 * Por que trigger e não PHP: os UPDATEs de moeda estão espalhados por dezenas
 * de arquivos (jogo, loja, café, aposta, admin). Um trigger pega todos, os de
 * hoje e os que ainda vão ser escritos, sem depender de ninguém lembrar.
 *
 * O que cada linha diz: quem (user_id), qual bolso (campo), quanto mudou
 * (delta, negativo quando saiu) e com quanto ficou (saldo_depois). A migração
 * também grava uma linha de marco zero (delta 0) por usuário, com o saldo do
 * dia em que o log nasceu — some os deltas de um período e pronto, é o total
 * daquele período de verdade.
 *
 * Rodar UMA vez no servidor: php migrations/migrate-games-moedas-log.php
 * Rodar de novo não duplica nada (IF NOT EXISTS + marco zero só na primeira).
 */

require_once __DIR__ . '/../backend/db.php';

$pdo = db();

echo "=== games_moedas_log: o ledger das moedas do Games ===\n\n";

echo "1. Criando a tabela...\n";
$pdo->exec("
    CREATE TABLE IF NOT EXISTS games_moedas_log (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        campo ENUM('pontos','fba_points') NOT NULL,
        delta INT NOT NULL COMMENT 'quanto mudou; negativo quando saiu',
        saldo_depois INT NOT NULL,
        criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user (user_id, campo, criado_em),
        INDEX idx_quando (criado_em)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
      COMMENT='Cada mudanca de moeda/FBA Point do Games, por trigger. Antes de 04/12/2026 nao ha historico, so saldo.'
");
echo "   ✓ games_moedas_log pronta.\n\n";

/* Os triggers não usam BEGIN/END de propósito: corpo de um comando só
   dispensa DELIMITER e passa inteiro pelo PDO. O FROM DUAL + WHERE é o jeito
   de só inserir quando a coluna de fato mudou. */
echo "2. Trigger das moedas (pontos)...\n";
$pdo->exec("DROP TRIGGER IF EXISTS games_moedas_log_pontos");
$pdo->exec("
    CREATE TRIGGER games_moedas_log_pontos
    AFTER UPDATE ON games_usuarios FOR EACH ROW
    INSERT INTO games_moedas_log (user_id, campo, delta, saldo_depois)
    SELECT NEW.id, 'pontos',
           COALESCE(NEW.pontos,0) - COALESCE(OLD.pontos,0),
           COALESCE(NEW.pontos,0)
      FROM DUAL
     WHERE COALESCE(NEW.pontos,0) <> COALESCE(OLD.pontos,0)
");
echo "   ✓ games_moedas_log_pontos armado.\n\n";

echo "3. Trigger dos FBA Points...\n";
$pdo->exec("DROP TRIGGER IF EXISTS games_moedas_log_fba");
$pdo->exec("
    CREATE TRIGGER games_moedas_log_fba
    AFTER UPDATE ON games_usuarios FOR EACH ROW
    INSERT INTO games_moedas_log (user_id, campo, delta, saldo_depois)
    SELECT NEW.id, 'fba_points',
           NEW.fba_points - OLD.fba_points,
           NEW.fba_points
      FROM DUAL
     WHERE NEW.fba_points <> OLD.fba_points
");
echo "   ✓ games_moedas_log_fba armado.\n\n";

echo "4. Marco zero (o saldo de hoje, delta 0, uma vez só)...\n";
$tem = (int)$pdo->query("SELECT COUNT(*) FROM games_moedas_log")->fetchColumn();
if ($tem === 0) {
    $pdo->exec("
        INSERT INTO games_moedas_log (user_id, campo, delta, saldo_depois)
        SELECT id, 'pontos', 0, COALESCE(pontos,0) FROM games_usuarios
    ");
    $pdo->exec("
        INSERT INTO games_moedas_log (user_id, campo, delta, saldo_depois)
        SELECT id, 'fba_points', 0, fba_points FROM games_usuarios
    ");
    $n = (int)$pdo->query("SELECT COUNT(*) FROM games_moedas_log")->fetchColumn();
    echo "   ✓ $n linhas de marco zero gravadas.\n\n";
} else {
    echo "   – o log já tem $tem linhas; marco zero não se repete.\n\n";
}

echo "=== Pronto. A partir de agora, toda moeda que entra ou sai fica escrita. ===\n";
echo "Total de um período: SUM(delta) com delta > 0 (ganhas) ou < 0 (gastas),\n";
echo "filtrado por criado_em. A retrospectiva de 2027 lê daqui.\n";
