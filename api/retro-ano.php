<?php
/**
 * Os dados da Retrospectiva do ano, em JSON, para o popup do dashboard.
 *
 * Não confundir com api/retrospectiva.php, que é outra coisa e já existia: lá é
 * o ranking da liga temporada a temporada (a página retrospectiva.php). Aqui é
 * o ano de UMA pessoa.
 *
 * TRAVA DE TESTE: por enquanto responde SÓ pro dono da liga. A retrospectiva
 * mostra o ano inteiro de uma pessoa de uma vez — número de troca, punição,
 * moeda, tempo de jogo — e isso precisa estar certo antes de qualquer GM ver o
 * dele. Para liberar pra todo mundo, é só apagar o bloco do RETRO_SO_DONO
 * abaixo (e o `$retroLiberado` do dashboard.php, que acende o card).
 *
 * Só leitura, com uma exceção: retroDaLiga() grava o retrato da liga no cache
 * (retrospectiva_cache). Nada do jogo é tocado.
 */

declare(strict_types=1);

require_once __DIR__ . '/../backend/auth.php';
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/retrospectiva.php';

header('Content-Type: application/json; charset=utf-8');

const RETRO_SO_DONO = 'medeirros99@gmail.com';

$user = getUserSession();
if (!$user) {
    http_response_code(401);
    echo json_encode(['erro' => 'Faça login.']);
    exit;
}
if (strtolower(trim((string)($user['email'] ?? ''))) !== RETRO_SO_DONO) {
    http_response_code(403);
    echo json_encode(['erro' => 'A retrospectiva ainda está em teste.']);
    exit;
}

try {
    $pdo = db();
    $eu = retroDoUsuario($pdo, (int)$user['id']);
    if (!$eu) {
        echo json_encode(['erro' => 'Você ainda não tem time — a retrospectiva começa no time.']);
        exit;
    }
    echo json_encode([
        'eu' => $eu,
        'liga' => retroDaLiga($pdo, isset($_GET['refazer'])),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[retrospectiva] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['erro' => 'Não deu pra montar a retrospectiva agora.']);
}
