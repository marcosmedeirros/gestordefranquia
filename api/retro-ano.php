<?php
/**
 * Os dados da Retrospectiva do ano, em JSON, para o popup do dashboard.
 *
 * Não confundir com api/retrospectiva.php, que é outra coisa e já existia: lá é
 * o ranking da liga temporada a temporada (a página retrospectiva.php). Aqui é
 * o ano de UMA pessoa.
 *
 * LIBERADA PRA TODO MUNDO em 04/12/2026, depois do período de teste só com o
 * dono. O banner do dashboard tem prazo (some em 15/12, ver $retroLiberado
 * lá), mas o endpoint fica: quem guardou o costume pode bater aqui depois.
 *
 * Só leitura, com uma exceção: retroDaLiga() grava o retrato da liga no cache
 * (retrospectiva_cache). Nada do jogo é tocado.
 */

declare(strict_types=1);

require_once __DIR__ . '/../backend/auth.php';
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/retrospectiva.php';

header('Content-Type: application/json; charset=utf-8');

$user = getUserSession();
if (!$user) {
    http_response_code(401);
    echo json_encode(['erro' => 'Faça login.']);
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
