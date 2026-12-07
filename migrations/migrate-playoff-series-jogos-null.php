<?php
/**
 * PLACAR DE PLAYOFF VIRA OPCIONAL (pedido do Marcos, 07/12/2026).
 *
 * "Quando não colocam o número do enfrentamento, pelo menos colocar quem
 * venceu." A série da T15 Coyotes x Goats nunca foi gravada porque o placar
 * não foi lançado — e com `jogos NOT NULL` não havia como gravar só o
 * vencedor. Agora `jogos` aceita NULL ("placar não informado"), e todos os
 * caminhos de gravação passam a salvar a série mesmo sem ele.
 *
 * Rodar UMA vez no servidor:
 *   php migrations/migrate-playoff-series-jogos-null.php
 */

require_once __DIR__ . '/../backend/db.php';

$pdo = db();

echo "=== playoff_series.jogos: NOT NULL -> NULL ===\n\n";

$col = $pdo->query("SHOW COLUMNS FROM playoff_series LIKE 'jogos'")->fetch(PDO::FETCH_ASSOC);
if (!$col) {
    echo "Coluna 'jogos' não existe — tabela no formato antigo? Nada feito.\n";
    exit(1);
}
if (strtoupper((string)$col['Null']) === 'YES') {
    echo "Já aceita NULL. Nada a fazer.\n";
    exit(0);
}

$pdo->exec('ALTER TABLE playoff_series MODIFY jogos TINYINT NULL');
echo "✓ jogos agora aceita NULL (série sem placar = só o vencedor).\n";
