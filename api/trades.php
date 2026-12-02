<?php
header('Content-Type: application/json');

require_once dirname(__DIR__) . '/backend/auth.php';
require_once dirname(__DIR__) . '/backend/db.php';
require_once dirname(__DIR__) . '/backend/helpers.php';
// Quem escolhe em cada vaga do draft (dono da pick + swap).
require_once dirname(__DIR__) . '/backend/draft_swaps.php';
require_once dirname(__DIR__) . '/backend/picks_usadas.php';   // pick escolhida nao se troca mais
require_once dirname(__DIR__) . '/backend/punicoes_regras.php'; // pick perdida por punicao nao se negocia
// Proteção de pick (só ELITE, só 1ª rodada) — regra e trava do ano seguinte.
require_once dirname(__DIR__) . '/backend/pick_protection.php';
// Rascunho de troca: a mesa guardada que ainda não foi proposta a ninguém.
require_once dirname(__DIR__) . '/backend/trade_rascunhos.php';

/**
 * OVR mínimo pra uma trade aceita virar aviso no grupo do WhatsApp e no n8n.
 * Abaixo disso a negociação acontece normal, só não é anunciada — o grupo é
 * pra trade que muda alguma coisa, não pra troca de banco.
 *
 * O número mora em backend/whatsapp.php: a dispensa usa o mesmo corte, e dois
 * lugares decidindo a mesma coisa divergem na primeira mudança.
 */
require_once dirname(__DIR__) . '/backend/whatsapp.php';
const TRADE_WHATS_OVR_MIN = WHATSAPP_OVR_MIN_ANUNCIO;

$user = getUserSession();
if (!$user) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Não autenticado']);
    exit;
}

$pdo = db();
ensurePlayerRestrictionColumns($pdo);
// Helpers para checar colunas/tabelas e detectar o campo de OVR
function columnExists(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM {$table} LIKE ?");
        $stmt->execute([$column]);
        return (bool)$stmt->fetch();
    } catch (Exception $e) { return false; }
}

function tableExists(PDO $pdo, string $table): bool {
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$table]);
        return $stmt->rowCount() > 0;
    } catch (Exception $e) { return false; }
}

function playerOvrColumn(PDO $pdo): string {
    return columnExists($pdo, 'players', 'ovr') ? 'ovr' : (columnExists($pdo, 'players', 'overall') ? 'overall' : 'ovr');
}

function postTradeWebhook(string $webhookUrl, array $payload, string $context, int $tradeId): void
{
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($body === false) {
        return;
    }

    $ch = curl_init($webhookUrl);
    if ($ch === false) {
        return;
    }

    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
    ];

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($response === false || $httpCode >= 400) {
        $err = curl_error($ch);
        error_log('[' . $context . '] failed trade_id=' . $tradeId . ' code=' . $httpCode . ' err=' . $err);
    }
    curl_close($ch);
}

function sendTradeWebhook(PDO $pdo, int $tradeId, string $event = 'trade_created'): void
{
    $webhookUrl = 'https://fbabrasil.com.br/nova-trade';

    $stmtTrade = $pdo->prepare('SELECT id, from_team_id, to_team_id, league, notes, status, created_at FROM trades WHERE id = ?');
    $stmtTrade->execute([$tradeId]);
    $trade = $stmtTrade->fetch(PDO::FETCH_ASSOC);
    if (!$trade) {
        return;
    }

    $stmtTeams = $pdo->prepare('
        SELECT t.id, t.city, t.name, t.league, u.name AS owner_name, u.phone AS owner_phone
        FROM teams t
        JOIN users u ON u.id = t.user_id
        WHERE t.id IN (?, ?)
    ');
    $stmtTeams->execute([(int)$trade['from_team_id'], (int)$trade['to_team_id']]);
    $teams = $stmtTeams->fetchAll(PDO::FETCH_ASSOC);
    $teamMap = [];
    foreach ($teams as $row) {
        $teamMap[(int)$row['id']] = $row;
    }

    $fromTeam = $teamMap[(int)$trade['from_team_id']] ?? null;
    $toTeam = $teamMap[(int)$trade['to_team_id']] ?? null;

    $itemsStmt = $pdo->prepare('SELECT * FROM trade_items WHERE trade_id = ?');
    $itemsStmt->execute([$tradeId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $pickIds = [];
    foreach ($items as $item) {
        if (!empty($item['pick_id'])) {
            $pickIds[] = (int)$item['pick_id'];
        }
    }

    $pickMap = [];
    if ($pickIds) {
        $pickIds = array_values(array_unique($pickIds));
        $placeholders = implode(',', array_fill(0, count($pickIds), '?'));
        $stmtPicks = $pdo->prepare("SELECT p.id, p.season_year, p.round, p.swap_type, p.protection, p.protection_resultado, p.original_team_id, t.city, t.name AS team_name FROM picks p JOIN teams t ON t.id = p.original_team_id WHERE p.id IN ($placeholders)");
        $stmtPicks->execute($pickIds);
        foreach ($stmtPicks->fetchAll(PDO::FETCH_ASSOC) as $pick) {
            $pickMap[(int)$pick['id']] = $pick;
        }
    }

    $fromPlayers = [];
    $toPlayers = [];
    $fromPicks = [];
    $toPicks = [];

    $ovrCol = playerOvrColumn($pdo);
    $hasSnapshot = columnExists($pdo, 'trade_items', 'player_name');

    foreach ($items as $item) {
        $isFrom = !empty($item['from_team']);
        $playerId = (int)($item['player_id'] ?? 0);
        $pickId = (int)($item['pick_id'] ?? 0);

        if ($playerId > 0) {
            $player = [
                'id' => $playerId,
                'name' => $hasSnapshot ? ($item['player_name'] ?? null) : null,
                'position' => $hasSnapshot ? ($item['player_position'] ?? null) : null,
                'ovr' => $hasSnapshot ? ($item['player_ovr'] ?? null) : null,
                'age' => $hasSnapshot ? ($item['player_age'] ?? null) : null,
            ];

            if (!$player['name']) {
                $stmtPlayer = $pdo->prepare("SELECT id, name, position, {$ovrCol} AS ovr, age FROM players WHERE id = ?");
                $stmtPlayer->execute([$playerId]);
                $row = $stmtPlayer->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    $player['name'] = $row['name'];
                    $player['position'] = $row['position'];
                    $player['ovr'] = $row['ovr'];
                    $player['age'] = $row['age'];
                }
            }

            if ($isFrom) {
                $fromPlayers[] = $player;
            } else {
                $toPlayers[] = $player;
            }
        }

        if ($pickId > 0) {
            $pick = $pickMap[$pickId] ?? null;
            $entry = [
                'id' => $pickId,
                'season_year' => $pick['season_year'] ?? null,
                'round' => $pick['round'] ?? null,
                'swap_type' => $pick['swap_type'] ?? null,
                'original_team' => $pick ? trim(($pick['city'] ?? '') . ' ' . ($pick['team_name'] ?? '')) : null,
                // So o nome, sem cidade: e o que vai entre parenteses quando a
                // pick e de outro time.
                'original_apelido' => $pick['team_name'] ?? null,
                'original_team_id' => $pick ? (int)($pick['original_team_id'] ?? 0) : 0,
                // A da PICK ganha da do item: depois do aceite é ela que vale,
                // e o item é só o que foi combinado. Antes do aceite a pick
                // ainda não tem nada e cai no item, que é o que o outro GM
                // precisa ver pra decidir.
                'protection' => ($pick['protection'] ?? null) ?: ($item['pick_protection'] ?? null),
                'protection_resultado' => $pick['protection_resultado'] ?? null,
            ];

            if ($isFrom) {
                $fromPicks[] = $entry;
            } else {
                $toPicks[] = $entry;
            }
        }
    }

    $payload = [
        'event' => $event,
        'trade_type' => 'single',
        'trade' => [
            'id' => (int)$trade['id'],
            'league' => $trade['league'],
            'status' => $trade['status'],
            'notes' => $trade['notes'],
            'created_at' => $trade['created_at'],
        ],
        'from_team' => $fromTeam ? [
            'id' => (int)$fromTeam['id'],
            'name' => trim(($fromTeam['city'] ?? '') . ' ' . ($fromTeam['name'] ?? '')),
            // Só o nome, sem a cidade: e o que vai do lado de cada item no aviso.
            'apelido' => trim((string)($fromTeam['name'] ?? '')),
            'league' => $fromTeam['league'] ?? null,
            'owner_name' => $fromTeam['owner_name'] ?? null,
        ] : null,
        'to_team' => $toTeam ? [
            'id' => (int)$toTeam['id'],
            'name' => trim(($toTeam['city'] ?? '') . ' ' . ($toTeam['name'] ?? '')),
            'apelido' => trim((string)($toTeam['name'] ?? '')),
            'league' => $toTeam['league'] ?? null,
            'owner_name' => $toTeam['owner_name'] ?? null,
            'owner_phone' => $toTeam['owner_phone'] ?? null,
        ] : null,
        'receiving_user_phone' => $toTeam['owner_phone'] ?? null,
        'items' => [
            'from' => [
                'players' => $fromPlayers,
                'picks' => $fromPicks,
            ],
            'to' => [
                'players' => $toPlayers,
                'picks' => $toPicks,
            ],
        ],
    ];

    /* O AVISO DO GRUPO NÃO ESPERA POST NENHUM.
       Estava atrás de dois POSTs HTTP de até 9s cada, e script que morre no
       meio leva o aviso junto sem deixar erro — foi assim que a quádrupla #691
       não saiu no The Pathetic em 27/09/2026. Enfileirar custa milissegundos,
       então vem primeiro; os webhooks, que são para fora, vêm depois e podem
       falhar à vontade. */
    $has80 = false;
    if ($event === 'trade_accepted') {
        foreach (array_merge($fromPlayers, $toPlayers) as $p) {
            if ((int)($p['ovr'] ?? 0) >= TRADE_WHATS_OVR_MIN) { $has80 = true; break; }
        }
    }

    // Grupo do WhatsApp — o mesmo pras quatro ligas, com a tag da liga no
    // texto. Só entra trade com jogador 82+, pra não encher o grupo com troca
    // de reserva.
    if ($has80) {
        try {
            require_once dirname(__DIR__) . '/backend/whatsapp.php';
            // As picks passam pelo mesmo enrich dos cards antes de virar
            // texto: sem isso elas chegam sem `draft_pick_number` e o
            // rótulo cai no "R1 2026" mesmo com a ordem já sorteada.
            $ligaTrade = (string)$trade['league'];
            whatsappParaGrupoPrincipal(
                $pdo,
                montarTextoTradeWhats(
                    $payload, $fromPlayers, $toPlayers,
                    enrichPickListWithDraftContext($pdo, $fromPicks, $ligaTrade),
                    enrichPickListWithDraftContext($pdo, $toPicks, $ligaTrade),
                    $ligaTrade
                ),
                'trade'
            );
        } catch (\Throwable $e) {
            error_log('[whatsapp-trade] ' . $e->getMessage());
        }
    }

    postTradeWebhook($webhookUrl, $payload, 'trade-webhook', $tradeId);

    if ($has80) {
        try {
                $stmtWh = $pdo->prepare('SELECT n8n_webhook_url FROM league_settings WHERE league = ?');
                $stmtWh->execute([$trade['league']]);
                $n8nUrl = $stmtWh->fetchColumn() ?: null;
                if ($n8nUrl) {
                    $n8nPayload = [
                        'event'       => 'trade_accepted',
                        'league'      => $trade['league'],
                        'trade_id'    => (int)$trade['id'],
                        'from_team'   => $payload['from_team']['name'] ?? null,
                        'to_team'     => $payload['to_team']['name'] ?? null,
                        'players_from'=> array_map(fn($p) => ['name' => $p['name'], 'ovr' => (int)($p['ovr'] ?? 0), 'position' => $p['position'] ?? null], $fromPlayers),
                        'players_to'  => array_map(fn($p) => ['name' => $p['name'], 'ovr' => (int)($p['ovr'] ?? 0), 'position' => $p['position'] ?? null], $toPlayers),
                        'picks_from'  => $fromPicks,
                        'picks_to'    => $toPicks,
                        'timestamp'   => date('c'),
                    ];
                    postTradeWebhook($n8nUrl, $n8nPayload, 'n8n-trade-webhook', $tradeId);
                }
            } catch (\Throwable $e) {
                error_log('[n8n-trade-webhook] error: ' . $e->getMessage());
            }

            // A timeline do X. Régua mais alta que a do grupo (X_OVR_MIN_TRADE
            // contra WHATSAPP_OVR_MIN_ANUNCIO): o grupo é da liga e aguenta
            // troca de reserva, a timeline é pública. Só enfileira — quem
            // posta é o cron, pra ninguém esperar o HTTP do X pra ver a trade
            // fechada na tela.
            try {
                require_once dirname(__DIR__) . '/backend/x_social.php';
                xTradeParaTimeline(
                    $pdo,
                    [
                        // Cruzado de propósito: o payload guarda o que cada um
                        // ENVIA, e o post fala de quem RECEBE.
                        ['time' => $payload['to_team']['name']   ?? 'Time B', 'recebe' => xItens($fromPlayers, $fromPicks)],
                        ['time' => $payload['from_team']['name'] ?? 'Time A', 'recebe' => xItens($toPlayers, $toPicks)],
                    ],
                    (string)$trade['league'],
                    (int)$trade['id'],
                    xMaiorOvr($fromPlayers, $toPlayers)
                );
            } catch (\Throwable $e) {
                error_log('[x-trade] ' . $e->getMessage());
            }
        }
}

/**
 * Como o jogador aparece no grupo: "Trevelin Queen (70/21y SG)".
 *
 * Ponto único porque a trade de dois times e a multi-trade montavam o mesmo
 * rótulo cada uma do seu jeito — e foi assim que a idade sumiu de um lado só.
 * OVR sem idade não diz muita coisa numa troca: 70 aos 21 e 70 aos 33 são
 * negócios opostos.
 */
function rotuloJogadorTradeWhats(array $p): string
{
    $dentro = (string)(int)($p['ovr'] ?? 0);
    if (!empty($p['age'])) $dentro .= '/' . (int)$p['age'] . 'y';
    if (!empty($p['position'])) $dentro .= ' ' . $p['position'];
    return ($p['name'] ?? 'Jogador') . ' (' . $dentro . ')';
}

/**
 * Os itens que um time recebe, cada um com o apelido de quem mandou.
 *
 * "Voodoos -> Tyson Chandler (84/28y C)". Sem o apelido, numa troca de três
 * times a lista não diz de onde cada peça veio.
 */
function listaItensTradeWhats(array $players, array $picks, string $deQuem = '', int $donoId = 0): array
{
    $pre = $deQuem !== '' ? $deQuem . ' -> ' : '';
    $itens = array_map(fn($p) => $pre . rotuloJogadorTradeWhats($p), $players);
    foreach ($picks as $pk) {
        $itens[] = $pre . rotuloPickTradeWhats($pk, $donoId);
    }
    return $itens ?: ['—'];
}

/**
 * Como a pick aparece: "R1 2031", ou "R1 2031 (Voodoos)" quando ela é de
 * outro time.
 *
 * Só cita a origem quando ela NÃO é de quem está mandando — pick própria com
 * o nome do próprio dono ao lado é ruído em toda linha. Nome sem cidade, como
 * o resto do aviso.
 */
function rotuloPickTradeWhats(array $pk, int $donoId = 0): string
{
    $ano   = $pk['season_year'] ?? $pk['year'] ?? '?';
    $round = $pk['round'] ?? '?';

    /*
     * PICK DO DRAFT QUE ESTÁ ROLANDO TEM NOME PRÓPRIO: "Escolha 18".
     *
     * "R1 2026" é como a pick se chama enquanto é uma aposta — ninguém sabe
     * onde vai cair. Depois da loteria ela tem número, e é por ele que a liga
     * fala dela. O grupo recebia "R1 2026" e tinha que abrir o site pra saber
     * se aquilo era a escolha 1 ou a 30, que é a diferença entre a troca ser
     * um assalto ou não.
     *
     * O número vem de applyDraftContextToPick(), o mesmo que os cards e a
     * Trade Machine usam — a mensagem não recalcula nada por conta própria.
     */
    $numero = (int)($pk['draft_pick_number'] ?? 0);
    $rot = $numero > 0 ? 'Escolha ' . $numero : 'R' . $round . ' ' . $ano;

    $origemId = (int)($pk['original_team_id'] ?? 0);
    $apelido  = trim((string)($pk['original_apelido'] ?? ''));
    if ($apelido !== '' && $origemId > 0 && $donoId > 0 && $origemId !== $donoId) {
        $rot .= ' (' . $apelido . ')';
    }

    // Protecao e swap entram entre colchetes, do lado. Sem isso uma pick
    // protegida Top 5 aparecia no grupo identica a uma pick limpa, e a
    // condicao — que e justamente o que muda o valor dela — so existia pra
    // quem abrisse o site. Os selos sao os MESMOS das telas.
    require_once __DIR__ . '/../backend/pick_protection.php';
    $selos = protecaoSelosTexto($pk);
    if ($selos !== '') $rot .= ' [' . $selos . ']';

    return $rot;
}

/**
 * Formata a trade pro grupo: a tag da liga, e o que cada time RECEBE.
 *
 * Era por quem ENVIA, e com três times ninguém conseguia responder "o que
 * sobrou pro meu time?" sem cruzar os blocos na cabeça. Agora cada bloco é um
 * time e o que entrou nele, com o apelido de quem mandou do lado de cada
 * item — a pergunta que o grupo faz é essa.
 */
function montarTextoTradeWhats(array $payload, array $fromPlayers, array $toPlayers, array $fromPicks, array $toPicks, ?string $league = null): string
{
    $nomeFrom = $payload['from_team']['name'] ?? 'Time A';
    $nomeTo   = $payload['to_team']['name']   ?? 'Time B';
    $idFrom   = (int)($payload['from_team']['id'] ?? 0);
    $idTo     = (int)($payload['to_team']['id'] ?? 0);

    // Com DOIS times, "envia" basta: só existe um remetente possível por
    // bloco, e escrever o nome dele em cada linha seria repetir o que o
    // cabeçalho acabou de dizer. O prefixo é coisa de multi-trade.
    //
    // O rodapé de bolinhas repete a cor da tag do começo — quem só bate o
    // olho no fim do grupo também sabe a liga na hora.
    $rodape = whatsappRodapeCorDaLiga($league);
    return implode("\n", array_merge(
        [whatsappTagDaLiga($league) . ' 🔄 *TRADE FECHADA*', ''],
        ['*' . $nomeFrom . '* envia:'],
        listaItensTradeWhats($fromPlayers, $fromPicks, '', $idFrom),
        [''],
        ['*' . $nomeTo . '* envia:'],
        listaItensTradeWhats($toPlayers, $toPicks, '', $idTo),
        $rodape !== '' ? ['', $rodape] : []
    ));
}

/**
 * Anota o número da escolha nas picks de uma multi-trade.
 *
 * O enrich trabalha sobre uma LISTA de picks, e aqui elas estão espalhadas
 * uma por item. Então extrai, anota de uma vez — uma consulta, não uma por
 * pick — e devolve pro lugar de onde saiu.
 */
function multiTradeItensComContextoDeDraft(PDO $pdo, array $itens, ?string $league): array
{
    $picks = [];
    foreach ($itens as $i => $it) {
        if (!empty($it['pick'])) $picks[$i] = $it['pick'];
    }
    if (!$picks) return $itens;

    // array_values porque o enrich devolve na ordem que recebeu; as chaves
    // originais voltam pelo array_combine logo abaixo.
    $anotadas = enrichPickListWithDraftContext($pdo, array_values($picks), $league);
    foreach (array_combine(array_keys($picks), $anotadas) as $i => $pk) {
        $itens[$i]['pick'] = $pk;
    }
    return $itens;
}

/** Mesma coisa pra multi-trade: um bloco "envia" por time envolvido. */
function montarTextoMultiTradeWhats(array $teams, array $items, ?string $league = null): string
{
    $nomePorId = $apelidoPorId = [];
    foreach ($teams as $t) {
        $id = (int)($t['id'] ?? 0);
        $nomePorId[$id] = $t['name'] ?? ('Time ' . ($t['id'] ?? '?'));
        $apelidoPorId[$id] = ($t['apelido'] ?? '') ?: $nomePorId[$id];
    }

    // Agrupa pelo time que RECEBE, com o apelido de quem mandou em cada linha.
    // Agrupado por quem envia, uma troca de três times obrigava a cruzar os
    // blocos pra saber o que sobrou pra cada um.
    $recebePorTime = [];
    foreach ($items as $it) {
        $para = (int)($it['to_team_id'] ?? 0);
        $de   = (int)($it['from_team_id'] ?? 0);
        if (!$para) continue;
        $pre = ($apelidoPorId[$de] ?? '') !== '' ? $apelidoPorId[$de] . ' -> ' : '';

        if (!empty($it['player'])) {
            $recebePorTime[$para][] = $pre . rotuloJogadorTradeWhats($it['player']);
        } elseif (!empty($it['pick'])) {
            // A origem da pick é comparada com QUEM ENVIA: numa multi-trade o
            // interessante é "essa pick nem era dele", e quem manda é a
            // referência pra isso.
            $recebePorTime[$para][] = $pre . rotuloPickTradeWhats($it['pick'], $de);
        }
    }

    $linhas = [whatsappTagDaLiga($league) . ' 🔄 *TRADE FECHADA* (' . count($recebePorTime) . ' times)', ''];
    foreach ($recebePorTime as $timeId => $itens) {
        $linhas[] = '*' . ($nomePorId[$timeId] ?? ('Time ' . $timeId)) . '* recebe:';
        $linhas = array_merge($linhas, $itens, ['']);
    }
    $texto = rtrim(implode("\n", $linhas));
    $rodape = whatsappRodapeCorDaLiga($league);
    return $rodape !== '' ? $texto . "\n\n" . $rodape : $texto;
}

/**
 * ANUNCIA UMA MULTI-TRADE NO GRUPO — de pé sozinha.
 *
 * O aviso morava dentro de sendMultiTradeWebhook, depois do POST pro n8n. Só
 * que aquela função existe pra falar com webhook: ela desiste cedo em vários
 * pontos (trade que não achou, JOIN que não casou) e faz uma chamada HTTP de
 * até 9 segundos ANTES de chegar no WhatsApp. Qualquer tropeço lá em cima
 * levava o anúncio junto, em silêncio — foi o que aconteceu com a multi-trade
 * #679 em 26/09/2026, de três times e com um 85 dentro.
 *
 * Aqui o anúncio não depende de webhook nenhum: monta o que precisa, aplica o
 * corte de OVR e manda. E devolve o motivo quando não manda, porque "não saiu
 * e ninguém sabe por quê" foi exatamente o problema.
 *
 * @return array{anunciou:bool, motivo:string}
 */
function anunciarMultiTradeNoGrupo(PDO $pdo, int $tradeId): array
{
    require_once dirname(__DIR__) . '/backend/whatsapp.php';

    $st = $pdo->prepare('SELECT id, league FROM multi_trades WHERE id = ?');
    $st->execute([$tradeId]);
    $trade = $st->fetch(PDO::FETCH_ASSOC);
    if (!$trade) return ['anunciou' => false, 'motivo' => 'trade não encontrada'];
    $liga = (string)$trade['league'];

    /* LEFT JOIN em users: o time entra no texto mesmo sem dono cadastrado.
       Com INNER, um time sem GM sumia do anúncio inteiro. */
    $st = $pdo->prepare("SELECT t.id, t.city, t.name
                           FROM multi_trade_teams mtt
                           JOIN teams t ON t.id = mtt.team_id
                          WHERE mtt.trade_id = ?");
    $st->execute([$tradeId]);
    $teams = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $teams[] = [
            'id'      => (int)$t['id'],
            'name'    => trim(($t['city'] ?? '') . ' ' . ($t['name'] ?? '')),
            'apelido' => trim((string)($t['name'] ?? '')),
        ];
    }
    if (count($teams) < 2) return ['anunciou' => false, 'motivo' => 'menos de 2 times'];

    $ovrCol = playerOvrColumn($pdo);
    /* A IDADE ENTRA AQUI. O rótulo do jogador já sabia mostrá-la — é a mesma
       função que a troca de dois times usa, e lá sai "Mike Conley (87/27y PG)".
       Na múltipla ela nunca era buscada, então o rótulo caía no ramo sem idade
       e o anúncio saía "Ebuka Okorie (77 PG)". */
    $st = $pdo->prepare("SELECT i.from_team_id, i.to_team_id, i.pick_id,
                                i.player_id, i.player_name, i.player_position, i.player_ovr,
                                i.player_age,
                                p.name AS p_name, p.position AS p_pos, p.{$ovrCol} AS p_ovr,
                                p.age AS p_age,
                                pk.season_year, pk.round, pk.swap_type, pk.protection,
                                pk.protection_resultado, pk.original_team_id,
                                ot.city AS o_city, ot.name AS o_name
                           FROM multi_trade_items i
                      LEFT JOIN players p  ON p.id  = i.player_id
                      LEFT JOIN picks   pk ON pk.id = i.pick_id
                      LEFT JOIN teams   ot ON ot.id = pk.original_team_id
                          WHERE i.trade_id = ?");
    $st->execute([$tradeId]);

    $items = [];
    $maiorOvr = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $i) {
        $player = null;
        if (!empty($i['player_id']) || !empty($i['player_name'])) {
            /* O snapshot do item ganha do cadastro quando o jogador já saiu do
               app (dispensado depois da troca): sem ele o anúncio perderia o
               nome e, pior, o OVR que decide se a trade é anunciável. */
            $ovr = (int)($i['p_ovr'] ?? 0) ?: (int)($i['player_ovr'] ?? 0);
            $player = [
                'name'     => $i['p_name'] ?? $i['player_name'] ?? 'Jogador',
                'ovr'      => $ovr,
                'position' => $i['p_pos'] ?? $i['player_position'] ?? null,
                // O cadastro manda; o snapshot cobre quem já saiu do app.
                'age'      => (int)($i['p_age'] ?? 0) ?: (int)($i['player_age'] ?? 0),
            ];
            if ($ovr > $maiorOvr) $maiorOvr = $ovr;
        }
        $pick = null;
        if (!empty($i['pick_id'])) {
            $pick = [
                'id'                   => (int)$i['pick_id'],
                'season_year'          => $i['season_year'] ?? null,
                'round'                => $i['round'] ?? null,
                'original_team'        => trim(($i['o_city'] ?? '') . ' ' . ($i['o_name'] ?? '')),
                'original_apelido'     => $i['o_name'] ?? null,
                'original_team_id'     => (int)($i['original_team_id'] ?? 0),
                'swap_type'            => $i['swap_type'] ?? null,
                'protection'           => $i['protection'] ?? null,
                'protection_resultado' => $i['protection_resultado'] ?? null,
            ];
        }
        if (!$player && !$pick) continue;
        $items[] = [
            'from_team_id' => (int)$i['from_team_id'],
            'to_team_id'   => (int)$i['to_team_id'],
            'player'       => $player,
            'pick'         => $pick,
        ];
    }
    if (!$items) return ['anunciou' => false, 'motivo' => 'sem itens'];

    if ($maiorOvr < TRADE_WHATS_OVR_MIN) {
        return ['anunciou' => false,
                'motivo' => "maior OVR {$maiorOvr}, abaixo do corte de " . TRADE_WHATS_OVR_MIN];
    }

    $texto = montarTextoMultiTradeWhats(
        $teams,
        multiTradeItensComContextoDeDraft($pdo, $items, $liga),
        $liga
    );

    /* ENFILEIRA E PRONTO — quem entrega é o worker.
       Aqui não se chama whatsappParaGrupoPrincipal() por duas razões. Ela
       desiste calada quando o bot está desligado ou o grupo não está
       cadastrado, e esta função dizia "anunciei" do mesmo jeito; e ela ainda
       tenta esvaziar a fila na hora, o que é HTTP para fora — coisa que não
       pode acontecer dentro da transação da troca. O INSERT sozinho custa
       milissegundos e é o que precisa ser atômico com a trade. */
    if (!whatsappAtivo($pdo)) {
        return ['anunciou' => false, 'motivo' => 'bot desligado'];
    }
    $grupo = trim((string)($pdo->query("SELECT grupo_principal FROM whatsapp_config WHERE id = 1")->fetchColumn() ?: ''));
    if ($grupo === '') {
        return ['anunciou' => false, 'motivo' => 'grupo principal não cadastrado'];
    }

    whatsappEnfileirar($pdo, $grupo, $texto, true, 'trade');
    return ['anunciou' => true, 'motivo' => "maior OVR {$maiorOvr}"];
}

function sendMultiTradePush(PDO $pdo, int $tradeId): void
{
    $pushFile = dirname(__DIR__) . '/backend/push.php';
    if (!file_exists($pushFile)) return;

    $stmtTrade = $pdo->prepare('SELECT created_by_team_id FROM multi_trades WHERE id = ?');
    $stmtTrade->execute([$tradeId]);
    $creatorTeamId = (int)($stmtTrade->fetchColumn() ?: 0);
    if (!$creatorTeamId) return;

    $stmtName = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(city,''), ' ', name)) FROM teams WHERE id = ?");
    $stmtName->execute([$creatorTeamId]);
    $creatorName = trim($stmtName->fetchColumn() ?: 'Um time');

    $stmtUsers = $pdo->prepare('SELECT t.user_id FROM multi_trade_teams mtt JOIN teams t ON t.id = mtt.team_id WHERE mtt.trade_id = ? AND mtt.team_id != ?');
    $stmtUsers->execute([$tradeId, $creatorTeamId]);
    $userIds = $stmtUsers->fetchAll(PDO::FETCH_COLUMN);
    if (empty($userIds)) return;

    require_once $pushFile;
    foreach ($userIds as $userId) {
        try {
            sendPushToUser($pdo, (int)$userId, [
                'title'      => 'Nova Trade Múltipla 🏀',
                'body'       => "{$creatorName} te incluiu em uma trade múltipla!",
                'url'        => '/trades.php',
                'primaryKey' => $tradeId,
            ], 'trade');
        } catch (Exception $e) {
            error_log('[multi-trade-push] trade_id=' . $tradeId . ' user=' . $userId . ' ' . $e->getMessage());
        }
    }
}

function sendTradePush(PDO $pdo, int $tradeId, string $event): void
{
    $pushFile = dirname(__DIR__) . '/backend/push.php';
    if (!file_exists($pushFile)) return;

    $stmt = $pdo->prepare('
        SELECT
            tf.user_id AS from_user_id,
            TRIM(CONCAT(COALESCE(tf.city,""), " ", tf.name)) AS from_team_name,
            tt.user_id AS to_user_id,
            TRIM(CONCAT(COALESCE(tt.city,""), " ", tt.name)) AS to_team_name
        FROM trades tr
        JOIN teams tf ON tf.id = tr.from_team_id
        JOIN teams tt ON tt.id = tr.to_team_id
        WHERE tr.id = ?
    ');
    $stmt->execute([$tradeId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return;

    $fromUserId   = (int)$row['from_user_id'];
    $toUserId     = (int)$row['to_user_id'];
    $fromTeamName = $row['from_team_name'];
    $toTeamName   = $row['to_team_name'];

    switch ($event) {
        case 'trade_created':
            $notifyUserId = $toUserId;
            $title = 'Nova Proposta de Trade 🏀';
            $body  = "{$fromTeamName} enviou uma proposta de trade para você!";
            break;
        case 'trade_accepted':
            $notifyUserId = $fromUserId;
            $title = 'Trade Aceito! ✅';
            $body  = "{$toTeamName} aceitou sua proposta de trade!";
            break;
        case 'trade_rejected':
            $notifyUserId = $fromUserId;
            $title = 'Trade Recusado ❌';
            $body  = "{$toTeamName} recusou sua proposta de trade.";
            break;
        default:
            return;
    }

    require_once $pushFile;
    try {
        sendPushToUser($pdo, $notifyUserId, [
            'title'      => $title,
            'body'       => $body,
            'url'        => '/trades.php?trade_id=' . $tradeId,
            'primaryKey' => $tradeId,
        ], 'trade');
    } catch (Exception $e) {
        error_log('[trade-push] exception trade_id=' . $tradeId . ' msg=' . $e->getMessage());
    }
}

function sendMultiTradeWebhook(PDO $pdo, int $tradeId, string $event = 'trade_created'): void
{
    $webhookUrl = 'https://fbabrasil.com.br/nova-trade';

    $stmtTrade = $pdo->prepare('SELECT id, league, notes, status, created_at, created_by_team_id FROM multi_trades WHERE id = ?');
    $stmtTrade->execute([$tradeId]);
    $trade = $stmtTrade->fetch(PDO::FETCH_ASSOC);
    if (!$trade) {
        return;
    }

    $stmtTeams = $pdo->prepare('
        SELECT t.id, t.city, t.name, t.league, u.name AS owner_name, u.phone AS owner_phone
        FROM multi_trade_teams mtt
        JOIN teams t ON t.id = mtt.team_id
        JOIN users u ON u.id = t.user_id
        WHERE mtt.trade_id = ?
    ');
    $stmtTeams->execute([$tradeId]);
    $teams = $stmtTeams->fetchAll(PDO::FETCH_ASSOC);

    $itemsStmt = $pdo->prepare('SELECT * FROM multi_trade_items WHERE trade_id = ?');
    $itemsStmt->execute([$tradeId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $pickIds = [];
    foreach ($items as $item) {
        if (!empty($item['pick_id'])) {
            $pickIds[] = (int)$item['pick_id'];
        }
    }

    $pickMap = [];
    if ($pickIds) {
        $pickIds = array_values(array_unique($pickIds));
        $placeholders = implode(',', array_fill(0, count($pickIds), '?'));
        $stmtPicks = $pdo->prepare("SELECT p.id, p.season_year, p.round, p.swap_type, p.protection, p.protection_resultado, p.original_team_id, t.city, t.name AS team_name FROM picks p JOIN teams t ON t.id = p.original_team_id WHERE p.id IN ($placeholders)");
        $stmtPicks->execute($pickIds);
        foreach ($stmtPicks->fetchAll(PDO::FETCH_ASSOC) as $pick) {
            $pickMap[(int)$pick['id']] = $pick;
        }
    }

    $ovrCol = playerOvrColumn($pdo);
    $hasSnapshot = columnExists($pdo, 'multi_trade_items', 'player_name');

    $payloadItems = [];
    foreach ($items as $item) {
        $player = null;
        $pick = null;

        $playerId = (int)($item['player_id'] ?? 0);
        if ($playerId > 0) {
            $player = [
                'id' => $playerId,
                'name' => $hasSnapshot ? ($item['player_name'] ?? null) : null,
                'position' => $hasSnapshot ? ($item['player_position'] ?? null) : null,
                'ovr' => $hasSnapshot ? ($item['player_ovr'] ?? null) : null,
                'age' => $hasSnapshot ? ($item['player_age'] ?? null) : null,
            ];

            if (!$player['name']) {
                $stmtPlayer = $pdo->prepare("SELECT id, name, position, {$ovrCol} AS ovr, age FROM players WHERE id = ?");
                $stmtPlayer->execute([$playerId]);
                $row = $stmtPlayer->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    $player['name'] = $row['name'];
                    $player['position'] = $row['position'];
                    $player['ovr'] = $row['ovr'];
                    $player['age'] = $row['age'];
                }
            }
        }

        $pickId = (int)($item['pick_id'] ?? 0);
        if ($pickId > 0) {
            $pickRow = $pickMap[$pickId] ?? null;
            $pick = [
                'id' => $pickId,
                'season_year' => $pickRow['season_year'] ?? null,
                'round' => $pickRow['round'] ?? null,
                'original_team' => $pickRow ? trim(($pickRow['city'] ?? '') . ' ' . ($pickRow['team_name'] ?? '')) : null,
                'original_apelido' => $pickRow['team_name'] ?? null,
                'original_team_id' => $pickRow ? (int)($pickRow['original_team_id'] ?? 0) : 0,
                // A da PICK ganha da do item: depois do aceite é ela que vale,
                // e o item é só o que foi combinado. Antes do aceite a pick
                // ainda não tem nada e cai no item, que é o que o outro GM
                // precisa ver pra decidir.
                'swap_type' => $pickRow['swap_type'] ?? null,
                'protection' => ($pickRow['protection'] ?? null) ?: ($item['pick_protection'] ?? null),
                'protection_resultado' => $pickRow['protection_resultado'] ?? null,
            ];
        }

        $payloadItems[] = [
            'from_team_id' => (int)($item['from_team_id'] ?? 0),
            'to_team_id' => (int)($item['to_team_id'] ?? 0),
            'player' => $player,
            'pick' => $pick,
        ];
    }

    $payloadTeams = [];
    foreach ($teams as $team) {
        $payloadTeams[] = [
            'id' => (int)$team['id'],
            'name' => trim(($team['city'] ?? '') . ' ' . ($team['name'] ?? '')),
            'apelido' => trim((string)($team['name'] ?? '')),
            'league' => $team['league'] ?? null,
            'owner_name' => $team['owner_name'] ?? null,
            'owner_phone' => $team['owner_phone'] ?? null,
        ];
    }

    $payload = [
        'event' => $event,
        'trade_type' => 'multi',
        'trade' => [
            'id' => (int)$trade['id'],
            'league' => $trade['league'],
            'status' => $trade['status'],
            'notes' => $trade['notes'],
            'created_at' => $trade['created_at'],
            'created_by_team_id' => (int)$trade['created_by_team_id'],
        ],
        'teams' => $payloadTeams,
        'items' => $payloadItems,
    ];

    postTradeWebhook($webhookUrl, $payload, 'multi-trade-webhook', $tradeId);

    // N8N webhook e grupo do WhatsApp — só em trade_accepted com jogador 82+
    if ($event === 'trade_accepted') {
        $allPlayers = array_filter(array_column($payloadItems, 'player'));
        $has80 = false;
        foreach ($allPlayers as $p) {
            if ((int)($p['ovr'] ?? 0) >= TRADE_WHATS_OVR_MIN) { $has80 = true; break; }
        }
        if ($has80) {
            try {
                $stmtWh = $pdo->prepare('SELECT n8n_webhook_url FROM league_settings WHERE league = ?');
                $stmtWh->execute([$trade['league']]);
                $n8nUrl = $stmtWh->fetchColumn() ?: null;
                if ($n8nUrl) {
                    $n8nPayload = [
                        'event'    => 'trade_accepted',
                        'league'   => $trade['league'],
                        'trade_id' => (int)$trade['id'],
                        'teams'    => $payloadTeams,
                        'items'    => array_map(fn($it) => [
                            'from_team_id' => $it['from_team_id'],
                            'to_team_id'   => $it['to_team_id'],
                            'player'       => $it['player'] ? ['name' => $it['player']['name'], 'ovr' => (int)($it['player']['ovr'] ?? 0), 'position' => $it['player']['position'] ?? null] : null,
                            'pick'         => $it['pick'],
                        ], $payloadItems),
                        'timestamp' => date('c'),
                    ];
                    postTradeWebhook($n8nUrl, $n8nPayload, 'n8n-multi-trade-webhook', $tradeId);
                }
            } catch (\Throwable $e) {
                error_log('[n8n-multi-trade-webhook] error: ' . $e->getMessage());
            }

            // O anúncio no grupo saiu daqui em 26/09/2026: ver
            // anunciarMultiTradeNoGrupo(), que os dois caminhos de aceite
            // chamam direto. Ficar pendurado depois do POST pro n8n fazia o
            // aviso morrer junto com qualquer tropeço do webhook.

            // A timeline do X, agrupada por quem RECEBE. Trade de três times
            // agrupada por quem envia obriga a cruzar os blocos pra saber o
            // que sobrou pra cada um — em 280 caracteres, ninguém cruza nada.
            try {
                require_once dirname(__DIR__) . '/backend/x_social.php';
                $nomePorId = [];
                foreach ($payloadTeams as $t) $nomePorId[(int)($t['id'] ?? 0)] = $t['name'] ?? 'Time';

                $porTime = $todosJogadores = [];
                foreach ($payloadItems as $it) {
                    $para = (int)($it['to_team_id'] ?? 0);
                    if (!isset($porTime[$para])) $porTime[$para] = ['jogadores' => [], 'picks' => []];
                    if (!empty($it['player'])) {
                        $porTime[$para]['jogadores'][] = $it['player'];
                        $todosJogadores[] = $it['player'];
                    } elseif (!empty($it['pick'])) {
                        $porTime[$para]['picks'][] = $it['pick'];
                    }
                }

                $blocos = [];
                foreach ($porTime as $id => $lado) {
                    $blocos[] = ['time' => $nomePorId[$id] ?? 'Time', 'recebe' => xItens($lado['jogadores'], $lado['picks'])];
                }

                xTradeParaTimeline($pdo, $blocos, (string)$trade['league'], (int)$trade['id'], xMaiorOvr($todosJogadores));
            } catch (\Throwable $e) {
                error_log('[x-multi-trade] ' . $e->getMessage());
            }
        }
    }
}

// Calcula o valor de um item de trade baseado em OVR+idade (jogador) ou rodada (pick)
function calcTradeItemValue(?int $ovr, ?int $age, ?int $round = null): int {
    if ($ovr !== null && $ovr > 0) {
        $val = $ovr;
        $age = $age ?? 25;
        if ($age <= 22)      $val += 18;
        elseif ($age <= 25)  $val += 12;
        elseif ($age <= 28)  $val += 6;
        elseif ($age <= 31)  $val += 0;
        elseif ($age <= 33)  $val -= 8;
        else                 $val -= 16;
        return max(1, $val);
    }
    return ($round === 1) ? 60 : 30;
}

// Snapshot dos jogadores nos itens da trade, para manter histórico mesmo se o jogador for dispensado
function ensureTradeItemSnapshotColumns(PDO $pdo): void {
    if (!tableExists($pdo, 'trade_items')) return;
    try {
        if (!columnExists($pdo, 'trade_items', 'player_name')) {
            $pdo->exec("ALTER TABLE trade_items ADD COLUMN player_name VARCHAR(255) NULL AFTER player_id");
        }
        if (!columnExists($pdo, 'trade_items', 'player_position')) {
            $pdo->exec("ALTER TABLE trade_items ADD COLUMN player_position VARCHAR(10) NULL AFTER player_name");
        }
        if (!columnExists($pdo, 'trade_items', 'player_age')) {
            $pdo->exec("ALTER TABLE trade_items ADD COLUMN player_age INT NULL AFTER player_position");
        }
        if (!columnExists($pdo, 'trade_items', 'player_ovr')) {
            $pdo->exec("ALTER TABLE trade_items ADD COLUMN player_ovr INT NULL AFTER player_age");
        }
    } catch (Exception $e) {
        // ignora falhas de migração em runtime
    }
}

ensureTradeItemSnapshotColumns($pdo);

function ensureTradeItemPickProtectionColumn(PDO $pdo): void {
    if (!tableExists($pdo, 'trade_items')) {
        return;
    }
    try {
        if (!columnExists($pdo, 'trade_items', 'pick_protection')) {
            $pdo->exec("ALTER TABLE trade_items ADD COLUMN pick_protection VARCHAR(20) NULL AFTER pick_id");
        }
    } catch (Exception $e) {
        // ignora caso não seja possível alterar em runtime
    }
}

ensureTradeItemPickProtectionColumn($pdo);

function ensureTradeItemPickSwapColumns(PDO $pdo): void {
    if (!tableExists($pdo, 'trade_items')) {
        return;
    }
    try {
        if (!columnExists($pdo, 'trade_items', 'pick_swap_role')) {
            $pdo->exec("ALTER TABLE trade_items ADD COLUMN pick_swap_role VARCHAR(2) NULL AFTER pick_id");
        }
        if (!columnExists($pdo, 'trade_items', 'pick_swap_pair_id')) {
            $pdo->exec("ALTER TABLE trade_items ADD COLUMN pick_swap_pair_id INT NULL AFTER pick_swap_role");
        }
    } catch (Exception $e) {
        // ignora caso não seja possível alterar em runtime
    }
}

function ensurePickSwapColumns(PDO $pdo): void {
    if (!tableExists($pdo, 'picks')) {
        return;
    }
    try {
        if (!columnExists($pdo, 'picks', 'swap_type')) {
            $pdo->exec("ALTER TABLE picks ADD COLUMN swap_type VARCHAR(2) NULL AFTER notes");
        }
        if (!columnExists($pdo, 'picks', 'swap_pair_pick_id')) {
            $pdo->exec("ALTER TABLE picks ADD COLUMN swap_pair_pick_id INT NULL AFTER swap_type");
        }
        if (!columnExists($pdo, 'picks', 'swap_locked')) {
            $pdo->exec("ALTER TABLE picks ADD COLUMN swap_locked TINYINT(1) NOT NULL DEFAULT 0 AFTER swap_pair_pick_id");
        }
    } catch (Exception $e) {
        // ignora caso não seja possível alterar em runtime
    }
}

ensureTradeItemPickSwapColumns($pdo);
ensurePickSwapColumns($pdo);

function ensureTradeItemValueColumns(PDO $pdo): void {
    foreach (['trade_items', 'multi_trade_items'] as $tbl) {
        if (!tableExists($pdo, $tbl)) continue;
        try {
            if (!columnExists($pdo, $tbl, 'item_value')) {
                $pdo->exec("ALTER TABLE {$tbl} ADD COLUMN item_value INT NULL AFTER player_ovr");
            }
        } catch (Exception $e) {}
    }
}
ensureTradeItemValueColumns($pdo);

function ensureTradeReactionsTable(PDO $pdo): void
{
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'trade_reactions'");
        if ($stmt->rowCount() > 0) {
            return;
        }
        $pdo->exec("CREATE TABLE trade_reactions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            trade_id INT NOT NULL,
            trade_type ENUM('single','multi') NOT NULL DEFAULT 'single',
            user_id INT NOT NULL,
            emoji VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_trade_reaction (trade_id, trade_type, user_id),
            INDEX idx_trade_reaction_trade (trade_id, trade_type),
            INDEX idx_trade_reaction_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    } catch (Exception $e) {
        // ignore
    }
}

function ensureTradeReactionsEmojiCollation(PDO $pdo): void
{
    try {
        $stmt = $pdo->query("SHOW FULL COLUMNS FROM trade_reactions LIKE 'emoji'");
        $col = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($col && stripos((string)$col['Collation'], 'utf8mb4_bin') === false) {
            $pdo->exec("ALTER TABLE trade_reactions MODIFY emoji VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL");
        }
    } catch (Exception $e) {
        // ignore
    }
}

function buildTradeReactionsMap(PDO $pdo, array $tradeIds, int $userId, string $tradeType): array
{
    if (empty($tradeIds)) {
        return [];
    }

    ensureTradeReactionsTable($pdo);
    ensureTradeReactionsEmojiCollation($pdo);

    $tradeIds = array_values(array_filter(array_map('intval', $tradeIds)));
    if (empty($tradeIds)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($tradeIds), '?'));
    $map = [];

    $stmtAgg = $pdo->prepare("SELECT trade_id, emoji, COUNT(*) AS total FROM trade_reactions WHERE trade_type = ? AND trade_id IN ($placeholders) GROUP BY trade_id, emoji");
    $stmtAgg->execute(array_merge([$tradeType], $tradeIds));
    while ($row = $stmtAgg->fetch(PDO::FETCH_ASSOC)) {
        $tid = (int)$row['trade_id'];
        if (!isset($map[$tid])) {
            $map[$tid] = [];
        }
        $map[$tid][] = [
            'emoji' => $row['emoji'],
            'count' => (int)$row['total']
        ];
    }

    $stmtMine = $pdo->prepare("SELECT trade_id, emoji FROM trade_reactions WHERE trade_type = ? AND user_id = ? AND trade_id IN ($placeholders)");
    $stmtMine->execute(array_merge([$tradeType, $userId], $tradeIds));
    $mineByTrade = [];
    while ($row = $stmtMine->fetch(PDO::FETCH_ASSOC)) {
        $mineByTrade[(int)$row['trade_id']] = (string)$row['emoji'];
    }

    foreach ($tradeIds as $tid) {
        $list = $map[$tid] ?? [];
        $mineEmoji = $mineByTrade[$tid] ?? null;
        if ($mineEmoji) {
            $found = false;
            foreach ($list as &$it) {
                if ($it['emoji'] === $mineEmoji) {
                    $it['mine'] = true;
                    $found = true;
                    break;
                }
            }
            unset($it);
            if (!$found) {
                $list[] = ['emoji' => $mineEmoji, 'count' => 0, 'mine' => true];
            }
        }
        $map[$tid] = $list;
    }

    return $map;
}

function ensureMultiTradeTables(PDO $pdo): void
{
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS multi_trades (
            id INT AUTO_INCREMENT PRIMARY KEY,
            league ENUM('ELITE','NEXT','RISE','ROOKIE') NULL,
            created_by_team_id INT NOT NULL,
            status ENUM('pending','accepted','cancelled') DEFAULT 'pending',
            notes TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_multi_trades_league (league),
            INDEX idx_multi_trades_status (status),
            FOREIGN KEY (created_by_team_id) REFERENCES teams(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS multi_trade_teams (
            id INT AUTO_INCREMENT PRIMARY KEY,
            trade_id INT NOT NULL,
            team_id INT NOT NULL,
            accepted_at TIMESTAMP NULL,
            UNIQUE KEY uniq_multi_trade_team (trade_id, team_id),
            INDEX idx_multi_trade_team (team_id),
            FOREIGN KEY (trade_id) REFERENCES multi_trades(id) ON DELETE CASCADE,
            FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS multi_trade_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            trade_id INT NOT NULL,
            from_team_id INT NOT NULL,
            to_team_id INT NOT NULL,
            player_id INT NULL,
            pick_id INT NULL,
            pick_protection VARCHAR(20) NULL,
            player_name VARCHAR(255) NULL,
            player_position VARCHAR(10) NULL,
            player_age INT NULL,
            player_ovr INT NULL,
            INDEX idx_multi_trade_item_trade (trade_id),
            INDEX idx_multi_trade_item_from (from_team_id),
            INDEX idx_multi_trade_item_to (to_team_id),
            FOREIGN KEY (trade_id) REFERENCES multi_trades(id) ON DELETE CASCADE,
            FOREIGN KEY (from_team_id) REFERENCES teams(id) ON DELETE CASCADE,
            FOREIGN KEY (to_team_id) REFERENCES teams(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    } catch (Exception $e) {
        // ignore migration errors
    }
}

ensureMultiTradeTables($pdo);

// Swap (SB/SW) na troca de 3+ times: mesmas colunas de trade_items, só que
// aqui a pick não tem "lado" (oferta/pedido) fixo — quem liga as duas é
// pick_swap_pair_id, igual na de 2 times.
function ensureMultiTradeItemPickSwapColumns(PDO $pdo): void {
    if (!tableExists($pdo, 'multi_trade_items')) {
        return;
    }
    try {
        if (!columnExists($pdo, 'multi_trade_items', 'pick_swap_role')) {
            $pdo->exec("ALTER TABLE multi_trade_items ADD COLUMN pick_swap_role VARCHAR(2) NULL AFTER pick_id");
        }
        if (!columnExists($pdo, 'multi_trade_items', 'pick_swap_pair_id')) {
            $pdo->exec("ALTER TABLE multi_trade_items ADD COLUMN pick_swap_pair_id INT NULL AFTER pick_swap_role");
        }
    } catch (Exception $e) {
        // ignora caso não seja possível alterar em runtime
    }
}

ensureMultiTradeItemPickSwapColumns($pdo);

/**
 * RECUSAR NÃO É CANCELAR, E A MÚLTIPLA NÃO SABIA A DIFERENÇA.
 *
 * O status era ENUM('pending','accepted','cancelled'): recusar uma troca de
 * 3+ times gravava 'cancelled', igualzinho a quem desistiu da própria
 * proposta. Na tela as duas viravam "Cancelada", e ninguém descobria que a
 * troca morreu porque ALGUÉM DISSE NÃO — nem quem disse.
 *
 * Pedido do Marcos (10/10/2026): "se uma trade múltipla for rejeitada, não
 * coloque como cancelada, coloque rejeitada por time que rejeitou".
 *
 * A troca de dois times já tinha 'rejected' desde sempre; isto é a múltipla
 * alcançando ela. O `rejected_by_team_id` existe porque numa múltipla a
 * recusa pode vir de qualquer um dos participantes — sem o nome, "Rejeitada"
 * responderia metade da pergunta.
 */
function ensureMultiTradeRejectedStatus(PDO $pdo): void
{
    if (!tableExists($pdo, 'multi_trades')) return;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM multi_trades LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        if ($col && stripos((string)($col['Type'] ?? ''), "'rejected'") === false) {
            $pdo->exec("ALTER TABLE multi_trades
                        MODIFY status ENUM('pending','accepted','cancelled','rejected')
                        DEFAULT 'pending'");
        }
        if (!columnExists($pdo, 'multi_trades', 'rejected_by_team_id')) {
            $pdo->exec("ALTER TABLE multi_trades
                        ADD COLUMN rejected_by_team_id INT NULL AFTER status");
        }
    } catch (Exception $e) {
        error_log('[multi-trade] status rejected: ' . $e->getMessage());
    }
}

ensureMultiTradeRejectedStatus($pdo);

// Garante coluna 'cycle' para controle de limite por ciclo de temporadas
function ensureTradeCycleColumn(PDO $pdo): void
{
    try {
        $col = $pdo->query("SHOW COLUMNS FROM trades LIKE 'cycle'")->fetch();
        if (!$col) {
            $pdo->exec("ALTER TABLE trades ADD COLUMN cycle INT NULL AFTER league");
        }
    } catch (Exception $e) {
        // Se não conseguir (permissões/sem tabela), segue sem ciclo
    }
}

function ensureTeamTradeCounterColumns(PDO $pdo): void
{
    try {
        $hasTradesUsed = $pdo->query("SHOW COLUMNS FROM teams LIKE 'trades_used'")->fetch();
        if (!$hasTradesUsed) {
            $pdo->exec("ALTER TABLE teams ADD COLUMN trades_used INT NOT NULL DEFAULT 0 AFTER current_cycle");
        }
        $hasTradesCycle = $pdo->query("SHOW COLUMNS FROM teams LIKE 'trades_cycle'")->fetch();
        if (!$hasTradesCycle) {
            $pdo->exec("ALTER TABLE teams ADD COLUMN trades_cycle INT NOT NULL DEFAULT 1 AFTER trades_used");
        }
    } catch (Exception $e) {
        // Se não conseguir (permissões), segue sem colunas
    }
}

function ensureTeamPunishmentColumns(PDO $pdo): void
{
    try {
        if (!columnExists($pdo, 'teams', 'ban_trades_until_cycle')) {
            $pdo->exec("ALTER TABLE teams ADD COLUMN ban_trades_until_cycle INT NULL AFTER trades_cycle");
        }
        if (!columnExists($pdo, 'teams', 'ban_trades_picks_until_cycle')) {
            $pdo->exec("ALTER TABLE teams ADD COLUMN ban_trades_picks_until_cycle INT NULL AFTER ban_trades_until_cycle");
        }
        if (!columnExists($pdo, 'teams', 'ban_fa_until_cycle')) {
            $pdo->exec("ALTER TABLE teams ADD COLUMN ban_fa_until_cycle INT NULL AFTER ban_trades_picks_until_cycle");
        }
    } catch (Exception $e) {
        // ignore
    }
}

function getTeamCurrentCycle(PDO $pdo, int $teamId): int
{
    if (!columnExists($pdo, 'teams', 'current_cycle')) {
        return 0;
    }
    $stmt = $pdo->prepare('SELECT current_cycle FROM teams WHERE id = ?');
    $stmt->execute([$teamId]);
    return (int)($stmt->fetchColumn() ?: 0);
}

/*
 * O BAN AGORA VEM DO MOTOR DE PUNIÇÕES, não de uma coluna em `teams`.
 *
 * A conta que estava aqui só sabia medir em ciclo: "$currentCycle <= $banUntil"
 * com o banUntil vindo do ciclo atual. Como ciclo são duas temporadas, o time
 * punido com "trades bloqueadas por uma temporada" ficava preso por duas, e o
 * "próxima temporada" prendia por quatro. O admin lia um prazo na tela e o
 * time cumpria outro.
 *
 * As assinaturas ficam: são oito chamadas espalhadas por este arquivo, e o
 * ponto aqui é trocar a régua, não mexer em quem pergunta.
 * @see backend/punicoes_regras.php
 */
function isTeamTradeBanned(PDO $pdo, int $teamId): bool
{
    require_once __DIR__ . '/../backend/punicoes_regras.php';
    return punicaoEfeitoAtivo($pdo, $teamId, 'BAN_TRADES') !== null;
}

function isTeamPickTradeBanned(PDO $pdo, int $teamId): bool
{
    require_once __DIR__ . '/../backend/punicoes_regras.php';
    return punicaoEfeitoAtivo($pdo, $teamId, 'BAN_TRADES_PICKS') !== null;
}

/** O motivo, pra mensagem de erro dizer por que e até quando. */
function tradeBanMotivo(PDO $pdo, int $teamId, string $efeito = 'BAN_TRADES'): string
{
    require_once __DIR__ . '/../backend/punicoes_regras.php';
    $p = punicaoEfeitoAtivo($pdo, $teamId, $efeito);
    if (!$p) return '';
    $txt = $p['label'];
    if (!empty($p['infracao'])) $txt .= ' — ' . $p['infracao'] . (!empty($p['artigo']) ? ' (' . $p['artigo'] . ')' : '');
    return $txt . ', ' . $p['texto'];
}

function isPickLastYearOfSprint(PDO $pdo, int $pickId): bool
{
    try {
        // Obtém season_year e liga via original_team_id (não muda com trocas)
        $stmtPick = $pdo->prepare(
            "SELECT p.season_year, t.league FROM picks p JOIN teams t ON t.id = p.original_team_id WHERE p.id = ? LIMIT 1"
        );
        $stmtPick->execute([$pickId]);
        $pick = $stmtPick->fetch(PDO::FETCH_ASSOC);
        if (!$pick) return false;

        // Último ano DE VERDADE do sprint: início da sprint + total de temporadas
        // dela (league_sprint_config.max_seasons). NÃO é o maior season_year que
        // já existe em `picks` — esse número é só o fim da janela rolante de
        // geração (5 anos à frente do calendário), então bate praticamente
        // sempre com a pick mais distante gerada, mesmo no começo da sprint, e
        // travava trade de pick que não tinha nada de especial.
        $sprint = sprintAtualDaLiga($pdo, (string)$pick['league']);
        if (!$sprint || empty($sprint['start_year'])) return false;

        $stmtConfig = $pdo->prepare('SELECT max_seasons FROM league_sprint_config WHERE league = ?');
        $stmtConfig->execute([$pick['league']]);
        $maxSeasons = (int)($stmtConfig->fetchColumn() ?: 0);
        if ($maxSeasons <= 0) return false;

        $lastYear = (int)$sprint['start_year'] + $maxSeasons - 1;
        return (int)$pick['season_year'] >= $lastYear;
    } catch (Exception $e) {
        return false;
    }
}

ensureTradeCycleColumn($pdo);
ensureTeamTradeCounterColumns($pdo);
ensureTeamPunishmentColumns($pdo);

function syncTeamTradeCounter(PDO $pdo, int $teamId): int
{
    try {
        $stmt = $pdo->prepare('SELECT current_cycle, trades_cycle, trades_used FROM teams WHERE id = ?');
        $stmt->execute([$teamId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return 0;
        }
        $currentCycle = (int)($row['current_cycle'] ?? 0);
        $tradesCycle = (int)($row['trades_cycle'] ?? 0);
        $tradesUsed = (int)($row['trades_used'] ?? 0);

        // Se trades_cycle ainda não estiver inicializado, alinhar com current_cycle e não zerar o contador.
        if ($currentCycle > 0 && $tradesCycle <= 0) {
            $pdo->prepare('UPDATE teams SET trades_cycle = ? WHERE id = ?')
                ->execute([$currentCycle, $teamId]);
            return $tradesUsed;
        }

        // Só zera quando já existe um ciclo anterior registrado e ele mudou
        if ($currentCycle > 0 && $tradesCycle > 0 && $tradesCycle !== $currentCycle) {
            $pdo->prepare('UPDATE teams SET trades_used = 0, trades_cycle = ? WHERE id = ?')
                ->execute([$currentCycle, $teamId]);
            return 0;
        }

        return $tradesUsed;
    } catch (Exception $e) {
        return 0;
    }
}

function getTeamTradesUsed(PDO $pdo, int $teamId): int
{
    // Primeiro tenta o novo modelo (campo em teams). 0 é um valor válido.
    try {
        $col = $pdo->query("SHOW COLUMNS FROM teams LIKE 'trades_used'")->fetch();
        $col2 = $pdo->query("SHOW COLUMNS FROM teams LIKE 'trades_cycle'")->fetch();
        if ($col && $col2) {
            return syncTeamTradeCounter($pdo, $teamId);
        }
    } catch (Exception $e) {
        // segue pro fallback
    }

    // Fallback antigo: contagem por ano (somente se o schema novo não existir)
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM trades WHERE status = 'accepted' AND YEAR(updated_at) = YEAR(NOW()) AND (from_team_id = ? OR to_team_id = ?)");
        $stmt->execute([$teamId, $teamId]);
        return (int) ($stmt->fetchColumn() ?? 0);
    } catch (Exception $e) {
        return 0;
    }
}

function getLeagueMaxTrades(PDO $pdo, string $league, int $default = 3): int
{
    try {
        $stmt = $pdo->prepare('SELECT max_trades FROM league_settings WHERE league = ?');
        $stmt->execute([$league]);
        $settings = $stmt->fetch();
        if ($settings && isset($settings['max_trades'])) {
            return (int) $settings['max_trades'];
        }
    } catch (Exception $e) {
        error_log('Erro ao buscar limite de trades: ' . $e->getMessage());
    }
    return $default;
}

function getTeamLeague(PDO $pdo, int $teamId): ?string
{
    $stmt = $pdo->prepare('SELECT league FROM teams WHERE id = ?');
    $stmt->execute([$teamId]);
    return $stmt->fetchColumn() ?: null;
}

/**
 * O limite de trocas DESTE time — o da liga menos o que a punição cortou.
 *
 * "Perda de 8 trades do ciclo" é pena de edital (ELITE/NEXT, infração 04) e
 * não cabia no limite por liga: o número era o mesmo pra todo mundo, então a
 * única forma de cortar trocas de um time era proibir todas. Meio-termo não
 * existia.
 *
 * O piso é zero: pena que corta mais trocas do que a liga dá vira proibição,
 * não crédito negativo.
 */
function getTeamMaxTrades(PDO $pdo, int $teamId, ?string $league = null, int $default = 3): int
{
    $league = $league ?: getTeamLeague($pdo, $teamId);
    $limite = getLeagueMaxTrades($pdo, (string)$league, $default);

    require_once __DIR__ . '/../backend/punicoes_regras.php';
    $corte = punicaoEfeitoAtivo($pdo, $teamId, 'PERDA_TRADES');
    if ($corte && (int)$corte['valor'] > 0) {
        $limite = max(0, $limite - (int)$corte['valor']);
    }
    return $limite;
}

/**
 * Trocas liberadas na liga? A comissão bloqueia (trades_enabled=0) durante a
 * atualização dos elencos — que muda OVR e, com isso, o salary cap — e só libera
 * quando os times estão atualizados. Sem registro = liberado (padrão histórico).
 */
function areTradesEnabled(PDO $pdo, ?string $league): bool
{
    if (!$league) return true;
    try {
        $stmt = $pdo->prepare('SELECT trades_enabled FROM league_settings WHERE league = ?');
        $stmt->execute([$league]);
        $val = $stmt->fetchColumn();
        return $val === false || $val === null || (int)$val === 1;
    } catch (Exception $e) {
        return true; // em erro de leitura, não trava o fluxo
    }
}

const TRADES_LOCKED_MSG = 'Trocas bloqueadas no momento — aguardando a atualização dos times (isso afeta o salary cap). Assim que a comissão liberar, você poderá enviar propostas.';

/**
 * Trade exige elenco atualizado dos DOIS lados: é a atualização que define
 * OVR/idade da temporada e, na ELITE, o salário que entra no cap. Negociar com
 * números velhos desequilibra a troca.
 *
 * Só passa a cobrar depois que o draft da temporada fechou — antes disso
 * ninguém atualizou ainda e travar tudo pararia a liga.
 *
 * Devolve a mensagem de erro, ou null se estiver liberado.
 */
function bloqueioPorElencoDesatualizado(PDO $pdo, array $teamIds, ?string $league): ?string
{
    /* RELIGADA em 02/12/2026, depois de consertar o que a derrubou.
     *
     * Ela foi desligada em 20/11 porque barrava quem JÁ TINHA atualizado, e
     * aí não havia o que fazer pra se livrar. Eram duas coisas:
     *
     *   · a conta de letras só enxergava VALOR QUE MUDOU. Quem abria a tela,
     *     conferia as letras que já estavam certas e salvava não mexia em
     *     hash nenhum, e seguia bloqueado;
     *   · jogador que chegou depois da foto da progression (draft, FA,
     *     troca) não tinha linha na foto e era invisível pra conta — o GM
     *     que montou o elenco do zero ficava com zero atualizados.
     *
     * As duas estão consertadas em backend/trava_elenco.php: salvar o elenco
     * depois da progression já conta, jogador novo conta, e nunca se pede
     * mais jogadores do que o time tem.
     */
    if (!$league) return null;

    /* A TRAVA POR ELENCO (backend/trava_elenco.php), 05/11/2026: estatísticas
       de pelo menos 6 jogadores antes/durante o draft, letras de pelo menos 6
       depois da progression. Vem ANTES do "só depois do draft" logo abaixo
       porque vale justamente antes dele — e é uma chave por liga, desligada
       por padrão. Falha de banco ali devolve null: nunca barra troca. */
    require_once __DIR__ . '/../backend/trava_elenco.php';
    $travaElenco = travaElencoBloqueio($pdo, $teamIds, $league);
    if ($travaElenco !== null) return $travaElenco;

    $season = temporadaAtivaDaLiga($pdo, $league);
    if (!$season) return null;
    $seasonId = (int)$season['id'];
    if (!draftConcluidoNaTemporada($pdo, $seasonId)) return null;

    foreach ($teamIds as $tid) {
        $tid = (int)$tid;
        if (!$tid || elencoAtualizadoNaTemporada($pdo, $tid, $seasonId)) continue;

        $st = $pdo->prepare("SELECT CONCAT(city,' ',name) FROM teams WHERE id = ?");
        $st->execute([$tid]);
        $nome = $st->fetchColumn() ?: 'Um dos times';
        return $nome . ' ainda não fez a atualização de elenco da temporada — trades só liberam depois disso.';
    }
    return null;
}

function normalizePickId(PDO $pdo, int $pickId): int
{
    $stmtPick = $pdo->prepare('SELECT * FROM picks WHERE id = ?');
    $stmtPick->execute([$pickId]);
    $pick = $stmtPick->fetch(PDO::FETCH_ASSOC);

    if (!$pick) {
        throw new Exception('Pick ID ' . $pickId . ' não encontrada');
    }

    $stmtDuplicates = $pdo->prepare('SELECT * FROM picks WHERE original_team_id = ? AND season_year = ? AND round = ? ORDER BY id ASC');
    $stmtDuplicates->execute([$pick['original_team_id'], $pick['season_year'], $pick['round']]);
    $duplicates = $stmtDuplicates->fetchAll(PDO::FETCH_ASSOC);

    if (count($duplicates) <= 1) {
        return $pickId;
    }

    // Prioriza o registro usado na trade ou qualquer registro manual
    $canonical = $duplicates[0];
    foreach ($duplicates as $dup) {
        if ((int)$dup['id'] === (int)$pickId) {
            $canonical = $dup;
            break;
        }
        if ((int)($canonical['auto_generated'] ?? 1) === 1 && (int)($dup['auto_generated'] ?? 1) === 0) {
            $canonical = $dup;
        }
    }

    $canonicalId = (int)$canonical['id'];

    $stmtUpdateTradeItems = $pdo->prepare('UPDATE trade_items SET pick_id = ? WHERE pick_id = ?');
    $stmtDeletePick = $pdo->prepare('DELETE FROM picks WHERE id = ?');

    foreach ($duplicates as $dup) {
        if ((int)$dup['id'] === $canonicalId) {
            continue;
        }

        // Atualiza o registro canônico com os dados do duplicado se ele for mais recente/manual
        if ((int)$dup['id'] === (int)$pickId) {
            $stmt = $pdo->prepare('UPDATE picks SET team_id = ?, season_id = ?, auto_generated = ?, notes = ?, last_owner_team_id = ? WHERE id = ?');
            $stmt->execute([
                $dup['team_id'],
                $dup['season_id'],
                $dup['auto_generated'],
                $dup['notes'],
                $dup['last_owner_team_id'],
                $canonicalId
            ]);
        }

        $stmtUpdateTradeItems->execute([$canonicalId, $dup['id']]);
        $stmtDeletePick->execute([$dup['id']]);
    }

    return $canonicalId;
}

function normalizePickPayloadList($raw): array
{
    if (!is_array($raw)) {
        return [];
    }

    $allowedProtections = ['top3', 'top5', 'top10', 'lottery'];
    $normalized = [];
    foreach ($raw as $entry) {
        if (is_array($entry)) {
            $pickId = isset($entry['id']) ? (int)$entry['id'] : null;
            if (!$pickId) {
                continue;
            }
            $protection = $entry['protection'] ?? null;
        } else {
            $pickId = (int)$entry;
            if (!$pickId) {
                continue;
            }
            $protection = null;
        }

        $protection = is_string($protection) ? strtolower($protection) : null;
        if (!in_array($protection, $allowedProtections, true)) {
            $protection = null;
        }

        $normalized[] = [
            'id' => $pickId,
            'protection' => $protection
        ];
    }

    return $normalized;
}

function fetchPickSwapInfo(PDO $pdo, int $pickId): array
{
    $stmt = $pdo->prepare('SELECT id, season_year, round, swap_type, swap_locked FROM picks WHERE id = ?');
    $stmt->execute([$pickId]);
    $pick = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$pick) {
        throw new Exception('Pick ID ' . $pickId . ' não encontrada');
    }
    return $pick;
}

/**
 * Ligas que NÃO permitem swap de picks em trocas.
 * RISE e ROOKIE não têm swap.
 */
function leagueAllowsSwap(?string $league): bool
{
    $league = strtoupper(trim((string)$league));
    return !in_array($league, ['RISE', 'ROOKIE'], true);
}

/**
 * Detecta menção a "swap" em texto livre (observações), para impedir que se
 * combine um swap por escrito em ligas que não têm swap.
 * Cobre variações comuns: swap, swaps, swapar, SWAP, s-w-a-p, s.w.a.p, s w a p.
 */
function noteMentionsSwap(?string $text): bool
{
    $text = trim((string)$text);
    if ($text === '') return false;
    // \b evita falso positivo (nenhuma palavra em português começa com "sw");
    // separador opcional cobre tentativas de burlar do tipo "s w a p" / "s.w.a.p"
    return preg_match('/\bs[\s._-]?w[\s._-]?a[\s._-]?p/iu', $text) === 1;
}

/** Mensagem padrão de recusa por menção a swap. */
function swapNotAllowedNoteMessage(?string $league): string
{
    return 'Não existe swap de picks na liga ' . strtoupper(trim((string)$league))
        . '. Remova a menção a "swap" da observação para enviar.';
}

function normalizeSwapPairs(PDO $pdo, array $offerPicks, array $requestPicks, array $swapPairs): array
{
    if (empty($swapPairs) || !is_array($swapPairs)) {
        return [];
    }

    $offerIds = array_map(static fn($p) => (int)($p['id'] ?? 0), $offerPicks);
    $requestIds = array_map(static fn($p) => (int)($p['id'] ?? 0), $requestPicks);
    $offerSet = array_flip(array_filter($offerIds));
    $requestSet = array_flip(array_filter($requestIds));

    $swapMap = [];
    $used = [];

    foreach ($swapPairs as $pair) {
        $offerPickId = (int)($pair['offer_pick_id'] ?? 0);
        $requestPickId = (int)($pair['request_pick_id'] ?? 0);
        $offerRole = strtoupper(trim((string)($pair['offer_role'] ?? '')));
        $requestRole = strtoupper(trim((string)($pair['request_role'] ?? '')));

        if (!$offerPickId || !$requestPickId) {
            throw new Exception('Swap inválido: picks não informadas.');
        }
        if (!isset($offerSet[$offerPickId]) || !isset($requestSet[$requestPickId])) {
            throw new Exception('Swap inválido: picks precisam estar na proposta.');
        }
        if ($offerRole === $requestRole || !in_array($offerRole, ['SB','SW'], true) || !in_array($requestRole, ['SB','SW'], true)) {
            throw new Exception('Swap inválido: defina SB e SW corretamente.');
        }
        if (!empty($used[$offerPickId]) || !empty($used[$requestPickId])) {
            throw new Exception('Swap inválido: pick duplicada em swaps.');
        }

        $offerPick = fetchPickSwapInfo($pdo, $offerPickId);
        $requestPick = fetchPickSwapInfo($pdo, $requestPickId);

        if ((int)$offerPick['season_year'] !== (int)$requestPick['season_year']) {
            throw new Exception('Swap inválido: picks de swap precisam ser do mesmo ano.');
        }
        if ((string)$offerPick['round'] !== (string)$requestPick['round']) {
            throw new Exception('Swap inválido: picks precisam ser da mesma rodada.');
        }
        // Só 1ª rodada tem swap. Faltava aqui: duas picks de 2ª rodada do mesmo
        // ano passavam por todas as checagens e viravam swap.
        if ((int)$offerPick['round'] !== 1) {
            throw new Exception('Swap inválido: só existe swap em pick de 1ª rodada.');
        }
        // Permite troca de picks swap normalmente, mas não permite swap de swap
        if (!empty($offerPick['swap_locked'])) {
            throw new Exception('Swap inválido: pick já está travada para swap.');
        }
        if (!empty($requestPick['swap_locked'])) {
            throw new Exception('Swap inválido: pick já está travada para swap.');
        }

        // Não permite marcar como swap uma pick que já é swap
        if ($offerRole === 'SW' && !empty($offerPick['swap_type'])) {
            throw new Exception('Swap inválido: não é permitido swap de swap.');
        }
        if ($requestRole === 'SW' && !empty($requestPick['swap_type'])) {
            throw new Exception('Swap inválido: não é permitido swap de swap.');
        }

        $swapMap[$offerPickId] = ['role' => $offerRole, 'pair_id' => $requestPickId];
        $swapMap[$requestPickId] = ['role' => $requestRole, 'pair_id' => $offerPickId];
        $used[$offerPickId] = true;
        $used[$requestPickId] = true;
    }

    return $swapMap;
}

/**
 * A mesma validação de normalizeSwapPairs(), pra troca de 3+ times.
 *
 * Ali existe "oferta" e "pedido" porque só tem dois lados. Aqui não: os itens
 * são uma lista solta de {from_team_id, to_team_id, pick_id}, então o par de
 * swap chega como {pick_id_a, pick_id_b, role_a, role_b} e quem garante que
 * as duas picks são de times DIFERENTES dentro do acordo é esta função — na
 * de 2 times isso já vinha de graça (oferta é sempre de um time, pedido do
 * outro).
 *
 * Espera $items no formato de $validatedItems do handler de multi_trades
 * (from_team_id, pick_id).
 */
function normalizeSwapPairsMulti(PDO $pdo, array $items, array $swapPairs): array
{
    if (empty($swapPairs) || !is_array($swapPairs)) {
        return [];
    }

    // pick_id -> time que está mandando ela NESTA troca, só entre as picks
    // que realmente fazem parte do acordo.
    $fromTeamOfPick = [];
    foreach ($items as $item) {
        if (!empty($item['pick_id'])) {
            $fromTeamOfPick[(int)$item['pick_id']] = (int)$item['from_team_id'];
        }
    }

    $swapMap = [];
    $used = [];

    foreach ($swapPairs as $pair) {
        $pickIdA = (int)($pair['pick_id_a'] ?? 0);
        $pickIdB = (int)($pair['pick_id_b'] ?? 0);
        $roleA = strtoupper(trim((string)($pair['role_a'] ?? '')));
        $roleB = strtoupper(trim((string)($pair['role_b'] ?? '')));

        if (!$pickIdA || !$pickIdB) {
            throw new Exception('Swap inválido: picks não informadas.');
        }
        if (!isset($fromTeamOfPick[$pickIdA]) || !isset($fromTeamOfPick[$pickIdB])) {
            throw new Exception('Swap inválido: picks precisam estar na troca.');
        }
        if ($roleA === $roleB || !in_array($roleA, ['SB','SW'], true) || !in_array($roleB, ['SB','SW'], true)) {
            throw new Exception('Swap inválido: defina SB e SW corretamente.');
        }
        if (!empty($used[$pickIdA]) || !empty($used[$pickIdB])) {
            throw new Exception('Swap inválido: pick duplicada em swaps.');
        }
        if ($fromTeamOfPick[$pickIdA] === $fromTeamOfPick[$pickIdB]) {
            throw new Exception('Swap inválido: as duas picks precisam vir de times diferentes.');
        }

        $pickA = fetchPickSwapInfo($pdo, $pickIdA);
        $pickB = fetchPickSwapInfo($pdo, $pickIdB);

        if ((int)$pickA['season_year'] !== (int)$pickB['season_year']) {
            throw new Exception('Swap inválido: picks de swap precisam ser do mesmo ano.');
        }
        if ((string)$pickA['round'] !== (string)$pickB['round']) {
            throw new Exception('Swap inválido: picks precisam ser da mesma rodada.');
        }
        if ((int)$pickA['round'] !== 1) {
            throw new Exception('Swap inválido: só existe swap em pick de 1ª rodada.');
        }
        if (!empty($pickA['swap_locked'])) {
            throw new Exception('Swap inválido: pick já está travada para swap.');
        }
        if (!empty($pickB['swap_locked'])) {
            throw new Exception('Swap inválido: pick já está travada para swap.');
        }
        if ($roleA === 'SW' && !empty($pickA['swap_type'])) {
            throw new Exception('Swap inválido: não é permitido swap de swap.');
        }
        if ($roleB === 'SW' && !empty($pickB['swap_type'])) {
            throw new Exception('Swap inválido: não é permitido swap de swap.');
        }

        $swapMap[$pickIdA] = ['role' => $roleA, 'pair_id' => $pickIdB];
        $swapMap[$pickIdB] = ['role' => $roleB, 'pair_id' => $pickIdA];
        $used[$pickIdA] = true;
        $used[$pickIdB] = true;
    }

    return $swapMap;
}


function buildDraftOrderMap(PDO $pdo, int $draftSessionId): array
{
    $map = [];
    try {
        $stmt = $pdo->prepare('SELECT id, team_id, original_team_id, pick_position, round FROM draft_order WHERE draft_session_id = ? ORDER BY round ASC, pick_position ASC, id ASC');
        $stmt->execute([$draftSessionId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        /* NADA DE CONTAR O QUE AINDA ESTÁ NA URNA. Este mapa vira o "Escolha
           N" das picks nas listagens de trade e no anúncio da troca no grupo.
           Durante a cerimônia da loteria, a vaga não revelada não entra: a
           pick sai sem número, como antes do sorteio. */
        $naUrna = draftPosicoesNaUrna($pdo, $draftSessionId);
        $overall = 1;
        foreach ($rows as $row) {
            if (isset($naUrna[(int)$row['pick_position']])) { $overall++; continue; }
            $key = (int)$row['original_team_id'] . '-' . (int)$row['round'];
            $map[$key] = [
                'draft_order_id' => (int)$row['id'],
                'team_id' => (int)$row['team_id'],
                'original_team_id' => (int)$row['original_team_id'],
                'round' => (int)$row['round'],
                'pick_position' => (int)$row['pick_position'],
                'pick_number' => $overall
            ];
            $overall++;
        }
    } catch (Exception $e) {
        return [];
    }
    return $map;
}

/**
 * O PAR DE CADA PICK EM SWAP, por ano e rodada.
 *
 * Devolve, pra cada pick: o tipo (SB/SW) e a ORIGEM da pick emparelhada — que
 * é o que liga o swap às duas vagas do draft.
 *
 * @return array<int,array{tipo:string,par_origem:int}>
 */
function buildSwapPairMap(PDO $pdo, int $ano): array
{
    $mapa = [];
    try {
        $st = $pdo->prepare("SELECT p.id, p.swap_type, par.original_team_id AS par_origem
                               FROM picks p
                               JOIN picks par ON par.id = p.swap_pair_pick_id
                              WHERE p.season_year = ? AND p.round = 1
                                AND p.swap_type IN ('SB','SW')
                                AND par.round = 1");
        $st->execute([$ano]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $mapa[(int)$r['id']] = [
                'tipo'       => strtoupper((string)$r['swap_type']),
                'par_origem' => (int)$r['par_origem'],
            ];
        }
    } catch (Throwable $e) {
        return [];
    }
    return $mapa;
}

function applyDraftContextToPick(array $pick, ?array $draftSession, array $draftMap, ?int $sessionSeasonId = null, ?int $sessionYear = null, array $swapMap = []): array
{
    if (!$draftSession) {
        return $pick;
    }
    /*
     * QUEM LIGA A PICK À VAGA É O ANO, não o season_id.
     *
     * Havia aqui uma comparação por season_id: se a pick tinha um e ele fosse
     * diferente do da sessão de draft, a anotação parava e o card mostrava
     * "Pick 2026 R1" em vez de "Escolha 18".
     *
     * Mas o season_id da pick é o da temporada em que ela foi GERADA ou
     * realocada pelo reciclador — não diz nada sobre qual draft vai
     * distribuí-la. Medido na ELITE: das 64 picks de 2026, 41 tinham
     * season_id 170 contra o 166 da sessão. Essas 41 nunca mostravam o
     * número; as outras 23 mostravam. Daí o comportamento parecer aleatório.
     *
     * O ano é a mesma chave que a Trade Machine, a página de Picks e a
     * sincronização da ordem usam. Agora vale sempre, com ou sem season_id.
     */
    if ($sessionYear && !empty($pick['season_year']) && (int)$pick['season_year'] !== $sessionYear) {
        return $pick;
    }
    $round = isset($pick['round']) ? (int)$pick['round'] : 0;
    $originalTeamId = isset($pick['original_team_id']) ? (int)$pick['original_team_id'] : 0;
    if ($round <= 0 || $originalTeamId <= 0) {
        return $pick;
    }
    $key = $originalTeamId . '-' . $round;
    if (!isset($draftMap[$key])) {
        return $pick;
    }
    $info = $draftMap[$key];

    /*
     * NO SWAP, A VAGA DA ORIGEM NÃO É A VAGA DO DONO.
     *
     * O mapa liga a pick à vaga pela ORIGEM dela, e isso vale pra pick comum.
     * Num swap não: as duas vagas do par são redistribuídas — a de número
     * menor vai pro dono da pick SB e a maior pro dono da SW.
     *
     * Medido na ELITE de 2027: a pick da vaga do Wyverns (escolha 10) é do
     * Buffalo, e a Trade Machine oferecia ao Buffalo a "Escolha 10" — que na
     * verdade é do Wyverns, porque o SB ficou com a melhor. O Buffalo escolhe
     * na 23.
     *
     * A troca é feita pelo PAR, e não por "a primeira vaga onde esse time
     * escolhe": cinco times da liga têm duas vagas na mesma rodada, e ali
     * "primeira" seria chute.
     */
    $pickId = (int)($pick['id'] ?? 0);
    if ($pickId && isset($swapMap[$pickId])) {
        $par = $swapMap[$pickId];
        $chavePar = $par['par_origem'] . '-' . $round;
        if ($par['par_origem'] > 0 && isset($draftMap[$chavePar])) {
            $vagaPar = $draftMap[$chavePar];
            $minha   = (int)$info['pick_position'];
            $dele    = (int)$vagaPar['pick_position'];
            // SB fica com a melhor das duas (número menor); SW com a pior.
            $queroAMelhor = ($par['tipo'] === 'SB');
            $melhor = $minha <= $dele ? $info : $vagaPar;
            $pior   = $minha <= $dele ? $vagaPar : $info;
            $info   = $queroAMelhor ? $melhor : $pior;
        }
    }

    $pick['draft_session_id'] = (int)$draftSession['id'];
    $pick['draft_pick_number'] = (int)$info['pick_number'];
    $pick['draft_pick_position'] = (int)$info['pick_position'];
    $pick['draft_round'] = (int)$info['round'];
    return $pick;
}

/**
 * A classe de picks que o draft desta temporada distribui.
 *
 * Os três usos desta função neste arquivo são a MESMA pergunta — ligar uma
 * pick à vaga do draft: o número da escolha no card da troca, a guarda do
 * syncDraftOrderPickOwner e a checagem do ano logo abaixo. Por isso ela
 * delega pra draftAnoDasPicks(), a mesma resposta que a Trade Machine, a
 * página de Picks e a sincronização da ordem usam.
 *
 * Aqui havia uma terceira escrita da conta do ano, com
 * `isset($row['start_year'], ...)` — e isset é verdadeiro pra ZERO, então
 * numa base com start_year = 0 ela devolvia "ano 1". Quando esse número sai
 * diferente do resto do sistema, a escolha perde o número no card e a
 * transferência da vaga no draft não acontece.
 *
 * O nome ficou por causa dos chamadores; o que ela responde é o ano do draft.
 */
function getSeasonDisplayYearById(PDO $pdo, int $seasonId): ?int
{
    $ano = draftAnoDasPicks($pdo, $seasonId);
    return $ano > 0 ? $ano : null;
}

/**
 * Cancela as trocas pendentes que ficaram impossíveis.
 *
 * Você propõe pelo LeBron, depois negocia o LeBron: a proposta continua lá,
 * pendente, oferecendo alguém que não é mais seu. Quem recebeu não tem como
 * saber, e aceitar só falha no meio da execução — com uma mensagem sobre
 * "jogador não pertence ao time de origem" que não explica nada.
 *
 * A regra é uma frase: o jogador tem que ainda pertencer ao lado que o está
 * colocando na mesa. Se não pertence, a troca não existe mais.
 *
 * É varredura e não gatilho de propósito. Jogador sai do elenco por troca,
 * dispensa, free agency e ajuste do admin — pendurar um gatilho em cada um
 * desses caminhos é garantir que o próximo caminho novo vai esquecer de
 * chamar. Aqui basta a foto do momento: quem está fora, está fora.
 *
 * Devolve quantas foram canceladas.
 */
/**
 * Esta troca do histórico ainda pode ser remontada no Trade Machine?
 *
 * "Refazer" só faz sentido enquanto as peças estiverem onde estavam. Se um
 * jogador da proposta já mudou de time, a troca não é mais aquela troca —
 * remontar traria uma versão pela metade, sem ninguém avisar, porque o
 * simulador simplesmente ignora item que não acha no elenco.
 *
 * A regra vale pros DOIS lados e pras picks também: pick negociada depois
 * some do lado de quem a oferecia igual a um jogador.
 *
 * @return array{0:bool,1:?string} [pode, motivo de não poder]
 */
function tradePodeSerRefeita(PDO $pdo, array $trade): array
{
    // Troca aceita não se refaz: ela já aconteceu. O botão é pra recusada,
    // cancelada e contraproposta — o que morreu sem acontecer.
    if (($trade['status'] ?? '') === 'accepted') return [false, 'Esta troca foi aceita.'];

    $de   = (int)$trade['from_team_id'];
    $para = (int)$trade['to_team_id'];

    try {
        $stJog  = $pdo->prepare('SELECT team_id, name FROM players WHERE id = ?');
        $stPick = $pdo->prepare('SELECT team_id FROM picks WHERE id = ?');

        // Cada lado tem que continuar dono do que oferecia.
        $lados = [
            ['offer_players',  'offer_picks',   $de],
            ['request_players','request_picks', $para],
        ];
        foreach ($lados as [$chaveJog, $chavePick, $dono]) {
            foreach (($trade[$chaveJog] ?? []) as $j) {
                $id = (int)($j['id'] ?? 0);
                if ($id <= 0) return [false, 'Um dos jogadores não existe mais.'];
                $stJog->execute([$id]);
                $atual = $stJog->fetch(PDO::FETCH_ASSOC);
                if (!$atual) return [false, trim((string)($j['name'] ?? 'Um jogador')) . ' não está mais na liga.'];
                if ((int)$atual['team_id'] !== $dono) {
                    return [false, trim((string)$atual['name']) . ' mudou de time desde então.'];
                }
            }
            foreach (($trade[$chavePick] ?? []) as $pk) {
                $id = (int)($pk['id'] ?? 0);
                if ($id <= 0) continue;
                $stPick->execute([$id]);
                $t = $stPick->fetchColumn();
                if ($t === false) return [false, 'Uma das picks não existe mais.'];
                if ((int)$t !== $dono) return [false, 'Uma das picks mudou de time desde então.'];
            }
        }
    } catch (Throwable $e) {
        error_log('[tradePodeSerRefeita] ' . $e->getMessage());
        return [false, null];
    }

    return [true, null];
}

/**
 * A múltipla do histórico ainda pode ser remontada?
 *
 * Mesma pergunta de tradePodeSerRefeita(), com uma diferença que muda a
 * consulta inteira: na troca de dois times o lado de cada item sai de
 * `from_team` (um booleano), e aqui cada item já traz `from_team_id` — a
 * múltipla não tem "proponente" e "recebedor", tem N times mandando coisa uns
 * pros outros. O dono esperado de cada peça é o from_team_id dela.
 *
 * Sem isto o botão nunca aparecia nas múltiplas: o front lê `pode_refazer`, e
 * essa listagem nunca preenchia o campo.
 *
 * @return array{0:bool,1:?string} [pode, motivo de não poder]
 */
function multiTradePodeSerRefeita(PDO $pdo, array $trade, array $items): array
{
    if (($trade['status'] ?? '') === 'accepted') return [false, 'Esta troca foi aceita.'];
    if (!$items) return [false, 'Esta troca não tem itens.'];

    try {
        $stJog  = $pdo->prepare('SELECT team_id, name FROM players WHERE id = ?');
        $stPick = $pdo->prepare('SELECT team_id FROM picks WHERE id = ?');

        foreach ($items as $item) {
            $dono = (int)($item['from_team_id'] ?? 0);
            if ($dono <= 0) continue;

            if (!empty($item['player_id'])) {
                $stJog->execute([(int)$item['player_id']]);
                $atual = $stJog->fetch(PDO::FETCH_ASSOC);
                $nome = trim((string)($item['player_name'] ?? 'Um jogador'));
                if (!$atual) return [false, $nome . ' não está mais na liga.'];
                if ((int)$atual['team_id'] !== $dono) {
                    return [false, trim((string)$atual['name']) . ' mudou de time desde então.'];
                }
            } elseif (!empty($item['pick_id'])) {
                $stPick->execute([(int)$item['pick_id']]);
                $t = $stPick->fetchColumn();
                if ($t === false) return [false, 'Uma das picks não existe mais.'];
                if ((int)$t !== $dono) return [false, 'Uma das picks mudou de time desde então.'];
            }
        }
    } catch (Throwable $e) {
        error_log('[multiTradePodeSerRefeita] ' . $e->getMessage());
        return [false, null];
    }

    return [true, null];
}

function cancelarTrocasImpossiveis(PDO $pdo, ?int $tradeIdIgnorar = null): int
{
    try {
        // ti.from_team diz de que lado o item entrou: TRUE = do proponente,
        // FALSE = do time que recebeu a proposta.
        $sql = "UPDATE trades t
                JOIN trade_items ti ON ti.trade_id = t.id AND ti.player_id IS NOT NULL
                JOIN players p ON p.id = ti.player_id
                   SET t.status = 'cancelled'
                 WHERE t.status = 'pending'
                   AND p.team_id <> IF(ti.from_team, t.from_team_id, t.to_team_id)";
        $params = [];
        if ($tradeIdIgnorar) { $sql .= " AND t.id <> ?"; $params[] = $tradeIdIgnorar; }

        $st = $pdo->prepare($sql);
        $st->execute($params);
        $n = $st->rowCount();
        if ($n > 0) error_log("[trades] {$n} troca(s) pendente(s) cancelada(s): jogador não é mais do time que oferecia");
        return $n;
    } catch (Throwable $e) {
        error_log('[trades] cancelar impossíveis: ' . $e->getMessage());
        return 0;
    }
}

function enrichPickListWithDraftContext(PDO $pdo, array $picks, ?string $league): array
{
    if (empty($picks)) {
        return $picks;
    }

    $seasonId = null;
    $seasonYear = null;
    foreach ($picks as $pick) {
        if (!$seasonId && !empty($pick['season_id'])) {
            $seasonId = (int)$pick['season_id'];
        }
        if (!$seasonYear && !empty($pick['season_year'])) {
            $seasonYear = (int)$pick['season_year'];
        }
        if ($seasonId || $seasonYear) {
            break;
        }
    }

    $draftSession = findActiveDraftSession($pdo, $league, $seasonId, $seasonYear);
    if (!$draftSession) {
        return $picks;
    }
    $draftMap = buildDraftOrderMap($pdo, (int)$draftSession['id']);
    if (empty($draftMap)) {
        return $picks;
    }

    $sessionSeasonId = !empty($draftSession['season_id']) ? (int)$draftSession['season_id'] : null;
    $sessionYear = null;
    if ($sessionSeasonId) {
        $sessionYear = getSeasonDisplayYearById($pdo, $sessionSeasonId);
    }

    // O par do swap decide qual das duas vagas e do dono desta pick.
    $swapMap = $sessionYear ? buildSwapPairMap($pdo, $sessionYear) : [];

    return array_map(static function ($pick) use ($draftSession, $draftMap, $sessionSeasonId, $sessionYear, $swapMap) {
        return applyDraftContextToPick($pick, $draftSession, $draftMap, $sessionSeasonId, $sessionYear, $swapMap);
    }, $picks);
}

function syncDraftOrderPickOwner(PDO $pdo, int $pickId, int $fromTeamId, int $toTeamId, ?string $league): void
{
    try {
        $stmtPick = $pdo->prepare('SELECT season_year, round, original_team_id FROM picks WHERE id = ?');
        $stmtPick->execute([$pickId]);
        $pick = $stmtPick->fetch(PDO::FETCH_ASSOC);
        if (!$pick) {
            return;
        }

        $seasonYear = !empty($pick['season_year']) ? (int)$pick['season_year'] : null;
        $draftSession = findActiveDraftSession($pdo, $league, null, $seasonYear);
        if (!$draftSession) {
            return;
        }

        // Só atualiza draft_order se a pick for do draft atual
        $isSameSeason = false;
        if (!empty($pick['season_year']) && !empty($draftSession['season_id'])) {
            $draftSessionYear = getSeasonDisplayYearById($pdo, (int)$draftSession['season_id']);
            if ($draftSessionYear && (int)$pick['season_year'] === $draftSessionYear) {
                $isSameSeason = true;
            }
        }
        if (!$isSameSeason) {
            return;
        }

        $round = (int)($pick['round'] ?? 0);
        $originalTeamId = (int)($pick['original_team_id'] ?? 0);
        if ($round <= 0 || $originalTeamId <= 0) {
            return;
        }

        $stmtUpdate = $pdo->prepare('UPDATE draft_order SET team_id = ?, traded_from_team_id = ? WHERE draft_session_id = ? AND original_team_id = ? AND round = ?');
        $stmtUpdate->execute([$toTeamId, $fromTeamId, (int)$draftSession['id'], $originalTeamId, $round]);
    } catch (Exception $e) {
        // Silencia para não bloquear a trade
    }
}

function isPickCurrentDraft(PDO $pdo, int $pickId, ?string $league = null): bool
{
    try {
        $stmt = $pdo->prepare('SELECT season_year, round, original_team_id FROM picks WHERE id = ?');
        $stmt->execute([$pickId]);
        $pick = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$pick || empty($pick['season_year'])) return false;

        $seasonYear = (int)$pick['season_year'];
        $draftSession = findActiveDraftSession($pdo, $league, null, $seasonYear);
        if (!$draftSession) return false;

        // Verifica se o ano do draft corresponde ao da pick
        $draftYear = getSeasonDisplayYearById($pdo, (int)$draftSession['season_id']);
        if (!$draftYear || $seasonYear !== $draftYear) return false;

        // Verifica se existe entrada no draft_order para essa pick
        $stmtOrder = $pdo->prepare('SELECT id FROM draft_order WHERE draft_session_id = ? AND original_team_id = ? AND round = ? LIMIT 1');
        $stmtOrder->execute([(int)$draftSession['id'], (int)$pick['original_team_id'], (int)$pick['round']]);
        return (bool)$stmtOrder->fetch();
    } catch (Exception $e) {
        return false;
    }
}

// Pegar time do usuário
$stmtTeam = $pdo->prepare('SELECT id FROM teams WHERE user_id = ? LIMIT 1');
$stmtTeam->execute([$user['id']]);
$team = $stmtTeam->fetch();
$teamId = $team['id'] ?? null;

/*
 * POST force_trade — executa a troca na hora, sem aceite.
 *
 * QUEM PODE: só admin. Chegou a aceitar o GM enquanto existiu o botão "Fiz
 * essa trade" na página de trades; o botão saiu em 26/09/2026 e o gate voltou
 * com ele, porque endpoint que executa troca sem aceite não deve ficar aberto
 * sem nenhuma tela que o use. Quem precisa registrar troca já combinada faz
 * pela Conferência (/revisao.php), que também guarda quem mexeu.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'force_trade') {
    if (!hasAdminAccess($pdo, (int)$user['id'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Sem permissão']);
        exit;
    }

    $data   = json_decode(file_get_contents('php://input'), true) ?? [];
    $league = strtoupper(trim($data['league'] ?? ''));
    $teams  = array_values(array_unique(array_map('intval', $data['teams'] ?? [])));
    $items  = $data['items'] ?? [];
    $notes  = trim($data['notes'] ?? '');

    if (!$league || count($teams) < 2) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Liga e pelo menos 2 times são obrigatórios.']);
        exit;
    }
    if (!is_array($items) || count($items) === 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Adicione pelo menos um item na troca.']);
        exit;
    }

    $validatedItems = [];
    foreach ($items as $item) {
        $fromId   = (int)($item['from_team_id'] ?? 0);
        $toId     = (int)($item['to_team_id']   ?? 0);
        $playerId = !empty($item['player_id']) ? (int)$item['player_id'] : null;
        $pickId   = !empty($item['pick_id'])   ? (int)$item['pick_id']   : null;
        if (!$fromId || !$toId || (!$playerId && !$pickId) || $fromId === $toId) continue;
        $validatedItems[] = compact('fromId', 'toId', 'playerId', 'pickId');
    }

    if (empty($validatedItems)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Nenhum item válido.']);
        exit;
    }

    try {
        $pdo->beginTransaction();

        $creatorId = $teams[0];
        if (!columnExists($pdo, 'multi_trades', 'cycle')) {
            $pdo->exec('ALTER TABLE multi_trades ADD COLUMN cycle INT NULL AFTER league');
        }
        $stmtForceCycle = $pdo->prepare('SELECT current_cycle FROM teams WHERE id = ?');
        $stmtForceCycle->execute([$creatorId]);
        $forceCycle = $stmtForceCycle->fetchColumn();
        $forceCycle = $forceCycle !== false ? (int)$forceCycle : null;

        $pdo->prepare('INSERT INTO multi_trades (league, created_by_team_id, notes, status, cycle) VALUES (?, ?, ?, ?, ?)')
            ->execute([$league, $creatorId, $notes, 'pending', $forceCycle]);
        $forceTradeId = (int)$pdo->lastInsertId();

        $stmtFT = $pdo->prepare('INSERT INTO multi_trade_teams (trade_id, team_id, accepted_at) VALUES (?, ?, NOW())');
        foreach ($teams as $tid) {
            $stmtFT->execute([$forceTradeId, $tid]);
        }

        $ovrCol       = playerOvrColumn($pdo);
        $hasSnap      = columnExists($pdo, 'multi_trade_items', 'player_name');
        $hasItemValue = columnExists($pdo, 'multi_trade_items', 'item_value');

        if ($hasSnap && $hasItemValue) {
            $stmtFTItem = $pdo->prepare('INSERT INTO multi_trade_items (trade_id, from_team_id, to_team_id, player_id, pick_id, pick_protection, player_name, player_position, player_age, player_ovr, item_value) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, NULL)');
        } elseif ($hasSnap) {
            $stmtFTItem = $pdo->prepare('INSERT INTO multi_trade_items (trade_id, from_team_id, to_team_id, player_id, pick_id, pick_protection, player_name, player_position, player_age, player_ovr) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?)');
        } else {
            $stmtFTItem = $pdo->prepare('INSERT INTO multi_trade_items (trade_id, from_team_id, to_team_id, player_id, pick_id) VALUES (?, ?, ?, ?, ?)');
        }

        $stmtTransferPlayer = $pdo->prepare(// Quem MUDA de time chega no BANCO, nunca titular. O role vinha junto do
        // time antigo: quem era titular lá desembarcava titular aqui, e o time
        // ficava com 6 no quinteto sem ninguém ter pedido. Banco é o único
        // destino seguro — quem quiser promove depois, e a promoção já valida
        // o limite de 5.
        "UPDATE players SET team_id = ?, was_traded = 1, role = 'Banco' WHERE id = ?");
        $stmtTransferPick   = $pdo->prepare('UPDATE picks SET team_id = ?, last_owner_team_id = ?, auto_generated = 0 WHERE id = ?');
        $stmtTransferDraft  = $pdo->prepare('UPDATE picks SET team_id = ? WHERE id = ?');

        foreach ($validatedItems as $vi) {
            $pName = null; $pPos = null; $pAge = null; $pOvr = null;
            if ($vi['playerId'] && $hasSnap) {
                $stmtPSnap = $pdo->prepare("SELECT name, position, age, {$ovrCol} AS ovr FROM players WHERE id = ?");
                $stmtPSnap->execute([$vi['playerId']]);
                $prow = $stmtPSnap->fetch(PDO::FETCH_ASSOC);
                if ($prow) { $pName = $prow['name']; $pPos = $prow['position']; $pAge = $prow['age']; $pOvr = $prow['ovr']; }
            }

            if ($hasSnap) {
                $stmtFTItem->execute([$forceTradeId, $vi['fromId'], $vi['toId'], $vi['playerId'], $vi['pickId'], $pName, $pPos, $pAge, $pOvr]);
            } else {
                $stmtFTItem->execute([$forceTradeId, $vi['fromId'], $vi['toId'], $vi['playerId'], $vi['pickId']]);
            }

            if ($vi['playerId']) {
                $stmtTransferPlayer->execute([$vi['toId'], $vi['playerId']]);
            }
            if ($vi['pickId']) {
                $nid = normalizePickId($pdo, $vi['pickId']);
                if (isPickCurrentDraft($pdo, $nid, $league)) {
                    $stmtTransferDraft->execute([$vi['toId'], $nid]);
                } else {
                    $stmtTransferPick->execute([$vi['toId'], $vi['fromId'], $nid]);
                }
                syncDraftOrderPickOwner($pdo, $nid, $vi['fromId'], $vi['toId'], $league);
            }
        }

        $pdo->prepare('UPDATE multi_trades SET status = ? WHERE id = ?')->execute(['accepted', $forceTradeId]);

        foreach ($teams as $tid) {
            syncTeamTradeCounter($pdo, (int)$tid);
        }
        $stmtFTInc = $pdo->prepare('UPDATE teams SET trades_used = trades_used + 1 WHERE id = ?');
        foreach ($teams as $tid) {
            $stmtFTInc->execute([(int)$tid]);
        }

        $pdo->commit();

        // Jogador mudou de time: rascunho de QUALQUER time que contava com ele
        // deixa de descrever algo possível.
        rascunhosLimparFurados($pdo);

        /* Primeiro o anúncio, pelo mesmo motivo do outro caminho de aceite:
           o que vem depois são chamadas HTTP que podem estourar o tempo de
           execução e levar o aviso junto. */
        try {
            $an = anunciarMultiTradeNoGrupo($pdo, $forceTradeId);
            if (!$an['anunciou']) error_log("[anuncio-trade] #{$forceTradeId} nao anunciada: {$an['motivo']}");
        } catch (\Throwable $e) { error_log('[anuncio-trade force] ' . $e->getMessage()); }

        /* Throwable, não Exception: um Error aqui (TypeError e parentes) não é
           Exception, escapava do catch e derrubava a requisição DEPOIS do
           commit — a troca ficava feita e a resposta nunca chegava. */
        try { sendMultiTradeWebhook($pdo, $forceTradeId, 'trade_accepted'); }
        catch (\Throwable $e) { error_log('[multi-trade-webhook force] ' . $e->getMessage()); }

        echo json_encode(['success' => true, 'trade_id' => $forceTradeId]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // Genérico pra quem lê (pode ser erro de SQL), mas registrado: sem
        // isto, uma trade que falha ao ser forçada some sem deixar rastro e
        // não há por onde começar a investigar.
        error_log('[trades/forcar] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Erro interno do servidor.']);
    }
    exit;
}

if (!$teamId) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Usuário sem time']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];

/* ── RASCUNHOS ────────────────────────────────────────────────────────────────
   Nada aqui notifica ninguém: rascunho é papel de rascunho, só o time que
   montou vê. A liga do rascunho é sempre a do usuário logado — como na
   criação da proposta, o time vem da sessão e não do corpo do pedido. */
if (($_GET['action'] ?? '') === 'rascunhos' && $method === 'GET') {
    rascunhosLimparFurados($pdo, (int)$teamId);
    $um = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($um > 0) {
        $dados = rascunhoDados($pdo, (int)$teamId, $um);
        if (!$dados) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Rascunho não encontrado. Ele pode ter sido apagado por causa de uma troca.']);
            exit;
        }
        echo json_encode(['success' => true, 'rascunho' => $dados]);
        exit;
    }
    echo json_encode([
        'success'   => true,
        'rascunhos' => rascunhosDoTime($pdo, (int)$teamId),
    ]);
    exit;
}

if (($_GET['action'] ?? '') === 'rascunho' && $method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $liga = strtoupper(trim((string)($user['league'] ?? '')));
    [$ok, $novoId, $erro] = rascunhoSalvar(
        $pdo, (int)$teamId, $liga,
        isset($data['rascunho_id']) ? (int)$data['rascunho_id'] : null,
        is_array($data['slots'] ?? null) ? $data['slots'] : [],
        is_array($data['itens'] ?? null) ? $data['itens'] : [],
        trim((string)($data['notes'] ?? ''))
    );
    if (!$ok) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $erro]);
        exit;
    }
    echo json_encode(['success' => true, 'rascunho_id' => $novoId,
                      'total' => rascunhosQuantos($pdo, (int)$teamId)]);
    exit;
}

if (($_GET['action'] ?? '') === 'rascunho' && $method === 'DELETE') {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int)($data['rascunho_id'] ?? $_GET['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'rascunho_id obrigatório']);
        exit;
    }
    if (!rascunhoApagar($pdo, (int)$teamId, $id)) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Rascunho não encontrado.']);
        exit;
    }
    echo json_encode(['success' => true, 'total' => rascunhosQuantos($pdo, (int)$teamId)]);
    exit;
}

// GET - Listar trades
if ($method === 'GET' && ($_GET['action'] ?? '') !== 'multi_trades') {
    $type = $_GET['type'] ?? 'received'; // received, sent, history
    
    // Antes de listar: troca que ficou impossível não pode aparecer como
    // pendente esperando uma resposta que vai falhar no aceite.
    cancelarTrocasImpossiveis($pdo);
    // Mesma coisa pelas picks: a que já virou jogador no draft não é mais
    // moeda de troca, mas continua na tabela e a proposta antiga seguia lá.
    cancelarTrocasComPickUsada($pdo);
    // E os rascunhos: ninguém foi avisado deles, então não é "cancelar" — o
    // que tinha um ativo fora do lugar simplesmente deixa de existir.
    rascunhosLimparFurados($pdo, (int)$teamId);

    $conditions = [];
    $params = [];
    
    if ($type === 'received') {
        $conditions[] = 't.to_team_id = ?';
        $conditions[] = "t.status = 'pending'";
        $params[] = $teamId;
    } elseif ($type === 'sent') {
        $conditions[] = 't.from_team_id = ?';
        $conditions[] = "t.status = 'pending'";
        $params[] = $teamId;
    } elseif ($type === 'league') {
        $conditions[] = '(COALESCE(t.league, from_team.league, to_team.league)) = ?';
        $conditions[] = "t.status = 'accepted'";
        $params[] = $user['league'];
    } else { // history
        $conditions[] = '(t.from_team_id = ? OR t.to_team_id = ?)';
        $conditions[] = "t.status IN ('accepted', 'rejected', 'cancelled', 'countered')";
        $params[] = $teamId;
        $params[] = $teamId;
    }

    // Só a sprint atual: sem isso, trade de sprint passada nunca some da tela.
    $sprintAtualTrades = sprintAtualDaLiga($pdo, (string)($user['league'] ?? ''));
    if ($sprintAtualTrades && !empty($sprintAtualTrades['start_date'])) {
        $conditions[] = 't.created_at >= ?';
        $params[] = $sprintAtualTrades['start_date'];
    }

    $whereClause = implode(' AND ', $conditions);
    
    $query = "
        SELECT 
            t.*,
            from_team.city as from_city,
            from_team.name as from_name,
            to_team.city as to_city,
            to_team.name as to_name
        FROM trades t
        JOIN teams from_team ON t.from_team_id = from_team.id
        JOIN teams to_team ON t.to_team_id = to_team.id
        WHERE $whereClause
        ORDER BY t.created_at DESC
    ";
    
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $trades = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $tradeIds = array_map('intval', array_column($trades, 'id'));
    $reactionsMap = buildTradeReactionsMap($pdo, $tradeIds, (int)$user['id'], 'single');
    
    $draftLeague = $user['league'] ?? null;
    // Para cada trade, buscar itens
    foreach ($trades as &$trade) {
        $trade['offer_players'] = [];
        $trade['offer_picks'] = [];
        $trade['request_players'] = [];
        $trade['request_picks'] = [];
        $trade['reactions'] = $reactionsMap[(int)$trade['id']] ?? [];

        try {
            $ovrCol = playerOvrColumn($pdo);
            $stmtOfferPlayers = $pdo->prepare(
                "SELECT
                          COALESCE(p.id, ti.player_id) AS id,
                          COALESCE(p.name, ti.player_name, CONCAT('Jogador #', ti.player_id)) AS name,
                    COALESCE(ti.player_position, p.position) AS position,
                    COALESCE(ti.player_age, p.age) AS age,
                    COALESCE(ti.player_ovr, p.{$ovrCol}) AS ovr,
                    p.{$ovrCol} AS current_ovr
              FROM trade_items ti
              LEFT JOIN players p ON p.id = ti.player_id
                      WHERE ti.trade_id = ? AND ti.from_team = TRUE AND ti.pick_id IS NULL"
            );
            $stmtOfferPlayers->execute([$trade['id']]);
            $trade['offer_players'] = $stmtOfferPlayers->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('Erro ao buscar jogadores oferecidos da trade #' . $trade['id'] . ': ' . $e->getMessage());
        }

        try {
            // ti.pick_swap_role vem preenchido desde a CRIAÇÃO da proposta — é o
            // que faz o SB/SW aparecer enquanto a trade ainda está pendente.
            // pk.swap_type só é gravado na tabela picks no ACEITE (ver o bloco de
            // 'accepted' mais abaixo), então sem esse fallback a pick aparecia sem
            // nenhuma etiqueta pra quem estava decidindo se aceitava o swap ou não.
            $stmtOfferPicks = $pdo->prepare('
                SELECT pk.*,
                       t.city as original_team_city, t.name as original_team_name,
                       lo.city as last_owner_city, lo.name as last_owner_name,
                       ti.pick_protection,
                       ti.pick_swap_role AS pending_swap_role,
                       ti.pick_swap_pair_id AS pending_swap_pair_id
                FROM picks pk
                JOIN trade_items ti ON pk.id = ti.pick_id
                JOIN teams t ON pk.original_team_id = t.id
                LEFT JOIN teams lo ON pk.last_owner_team_id = lo.id
                WHERE ti.trade_id = ? AND ti.from_team = TRUE AND ti.pick_id IS NOT NULL
            ');
            $stmtOfferPicks->execute([$trade['id']]);
            $trade['offer_picks'] = enrichPickListWithDraftContext($pdo, $stmtOfferPicks->fetchAll(PDO::FETCH_ASSOC), $draftLeague);
        } catch (PDOException $e) {
            error_log('Erro ao buscar picks oferecidas da trade #' . $trade['id'] . ': ' . $e->getMessage());
        }

        try {
            $ovrCol = playerOvrColumn($pdo);
            $stmtRequestPlayers = $pdo->prepare(
                "SELECT
                          COALESCE(p.id, ti.player_id) AS id,
                          COALESCE(p.name, ti.player_name, CONCAT('Jogador #', ti.player_id)) AS name,
                    COALESCE(ti.player_position, p.position) AS position,
                    COALESCE(ti.player_age, p.age) AS age,
                    COALESCE(ti.player_ovr, p.{$ovrCol}) AS ovr,
                    p.{$ovrCol} AS current_ovr
              FROM trade_items ti
              LEFT JOIN players p ON p.id = ti.player_id
                      WHERE ti.trade_id = ? AND ti.from_team = FALSE AND ti.pick_id IS NULL"
            );
            $stmtRequestPlayers->execute([$trade['id']]);
            $trade['request_players'] = $stmtRequestPlayers->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('Erro ao buscar jogadores pedidos da trade #' . $trade['id'] . ': ' . $e->getMessage());
        }

        try {
            $stmtRequestPicks = $pdo->prepare('
                SELECT pk.*,
                       t.city as original_team_city, t.name as original_team_name,
                       lo.city as last_owner_city, lo.name as last_owner_name,
                       ti.pick_protection,
                       ti.pick_swap_role AS pending_swap_role,
                       ti.pick_swap_pair_id AS pending_swap_pair_id
                FROM picks pk
                JOIN trade_items ti ON pk.id = ti.pick_id
                JOIN teams t ON pk.original_team_id = t.id
                LEFT JOIN teams lo ON pk.last_owner_team_id = lo.id
                WHERE ti.trade_id = ? AND ti.from_team = FALSE AND ti.pick_id IS NOT NULL
            ');
            $stmtRequestPicks->execute([$trade['id']]);
            $trade['request_picks'] = enrichPickListWithDraftContext($pdo, $stmtRequestPicks->fetchAll(PDO::FETCH_ASSOC), $draftLeague);
        } catch (PDOException $e) {
            error_log('Erro ao buscar picks pedidas da trade #' . $trade['id'] . ': ' . $e->getMessage());
        }

        // Dá pra remontar esta troca no Trade Machine? Só faz sentido no
        // histórico, onde existe o botão de refazer.
        if ($type === 'history') {
            [$trade['pode_refazer'], $trade['refazer_motivo']] = tradePodeSerRefeita($pdo, $trade);
        }
    }

    echo json_encode(['success' => true, 'trades' => $trades]);
    exit;
}

// GET - Listar trades multiplas
if ($method === 'GET' && ($_GET['action'] ?? '') === 'multi_trades') {
    $type = $_GET['type'] ?? 'received';

    $conditions = [];
    $params = [];
    if ($type === 'received') {
        $conditions[] = 'mt.status = "pending"';
        $conditions[] = 'mtt.team_id = ?';
        $params[] = $teamId;
    } elseif ($type === 'sent') {
        $conditions[] = 'mt.status = "pending"';
        $conditions[] = 'mt.created_by_team_id = ?';
        $params[] = $teamId;
    } elseif ($type === 'league') {
        $conditions[] = '(mt.league = ?)';
        $conditions[] = 'mt.status = "accepted"';
        $params[] = $user['league'];
    } else {
        /* 'rejected' entra aqui junto com as outras duas: ele é novo (antes
           recusar gravava 'cancelled'), e sem este IN a troca recusada sumia
           do histórico em vez de aparecer recusada. */
        $conditions[] = 'mtt.team_id = ?';
        $conditions[] = 'mt.status IN ("accepted","cancelled","rejected")';
        $params[] = $teamId;
    }

    // Só a sprint atual: mesma regra da listagem de trades simples acima.
    $sprintAtualMulti = sprintAtualDaLiga($pdo, (string)($user['league'] ?? ''));
    if ($sprintAtualMulti && !empty($sprintAtualMulti['start_date'])) {
        $conditions[] = 'mt.created_at >= ?';
        $params[] = $sprintAtualMulti['start_date'];
    }

    $whereClause = implode(' AND ', $conditions);
    /* `rejected_by_name` é quem disse não. Sem o nome, a tela só saberia
       escrever Rejeitada — e numa troca de 3+ times essa é a metade menos
       útil da resposta. @see ensureMultiTradeRejectedStatus */
    $query = "
        SELECT mt.*,
               (SELECT COUNT(*) FROM multi_trade_teams WHERE trade_id = mt.id) AS teams_total,
               (SELECT COUNT(*) FROM multi_trade_teams WHERE trade_id = mt.id AND accepted_at IS NOT NULL) AS teams_accepted,
               (SELECT TRIM(CONCAT(COALESCE(rt.city,''),' ',COALESCE(rt.name,'')))
                  FROM teams rt WHERE rt.id = mt.rejected_by_team_id) AS rejected_by_name
        FROM multi_trades mt
        JOIN multi_trade_teams mtt ON mtt.trade_id = mt.id
        WHERE {$whereClause}
        GROUP BY mt.id
        ORDER BY mt.created_at DESC
    ";
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $trades = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $tradeIds = array_map('intval', array_column($trades, 'id'));
    $reactionsMap = buildTradeReactionsMap($pdo, $tradeIds, (int)$user['id'], 'multi');

    $draftLeague = $user['league'] ?? null;
    $draftSession = findActiveDraftSession($pdo, $draftLeague, null, null);
    $draftMap = $draftSession ? buildDraftOrderMap($pdo, (int)$draftSession['id']) : [];
    $sessionSeasonId = $draftSession && !empty($draftSession['season_id']) ? (int)$draftSession['season_id'] : null;
    $sessionYear = null;
    if ($sessionSeasonId) {
        try {
            $stmtSeason = $pdo->prepare('SELECT year FROM seasons WHERE id = ?');
            $stmtSeason->execute([$sessionSeasonId]);
            $sessionYear = (int)($stmtSeason->fetchColumn() ?: 0);
        } catch (Exception $e) {
            $sessionYear = null;
        }
    }
    // Mesma correção da trade de dois times: no swap, a vaga da origem não é
    // a vaga do dono.
    $swapMapMulti = $sessionYear ? buildSwapPairMap($pdo, $sessionYear) : [];

    foreach ($trades as &$trade) {
        $trade['is_multi'] = true;
        $trade['reactions'] = $reactionsMap[(int)$trade['id']] ?? [];
        $tradeId = (int)$trade['id'];
        $stmtMy = $pdo->prepare('SELECT accepted_at FROM multi_trade_teams WHERE trade_id = ? AND team_id = ?');
        $stmtMy->execute([$tradeId, $teamId]);
        $trade['my_accepted'] = (bool)$stmtMy->fetchColumn();
        $stmtTeams = $pdo->prepare('SELECT t.id, t.city, t.name FROM multi_trade_teams mtt JOIN teams t ON t.id = mtt.team_id WHERE mtt.trade_id = ?');
        $stmtTeams->execute([$tradeId]);
        $trade['teams'] = $stmtTeams->fetchAll(PDO::FETCH_ASSOC);

        $stmtItems = $pdo->prepare('SELECT * FROM multi_trade_items WHERE trade_id = ?');
        $stmtItems->execute([$tradeId]);
        $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

        $ovrCol = playerOvrColumn($pdo);
        $stmtPickInfo = $pdo->prepare('SELECT pk.*, t.city as original_team_city, t.name as original_team_name, lo.city as last_owner_city, lo.name as last_owner_name FROM picks pk JOIN teams t ON pk.original_team_id = t.id LEFT JOIN teams lo ON pk.last_owner_team_id = lo.id WHERE pk.id = ?');
        foreach ($items as &$item) {
            $item['current_ovr'] = null;
            if ($item['player_id']) {
                $stmtP = $pdo->prepare("SELECT name, position, age, {$ovrCol} AS ovr FROM players WHERE id = ?");
                $stmtP->execute([(int)$item['player_id']]);
                $p = $stmtP->fetch(PDO::FETCH_ASSOC) ?: [];
                if (!$item['player_name'] || !$item['player_ovr']) {
                    $item['player_name'] = $item['player_name'] ?: ($p['name'] ?? null);
                    $item['player_position'] = $item['player_position'] ?: ($p['position'] ?? null);
                    $item['player_age'] = $item['player_age'] ?: ($p['age'] ?? null);
                    $item['player_ovr'] = $item['player_ovr'] ?: ($p['ovr'] ?? null);
                }
                $item['current_ovr'] = $p['ovr'] ?? null;
            }
            if ($item['pick_id']) {
                $stmtPickInfo->execute([(int)$item['pick_id']]);
                $pick = $stmtPickInfo->fetch(PDO::FETCH_ASSOC) ?: [];
                $item['season_year'] = $pick['season_year'] ?? null;
                $item['round'] = $pick['round'] ?? null;
                $item['original_team_id'] = $pick['original_team_id'] ?? null;
                $item['original_team_city'] = $pick['original_team_city'] ?? null;
                $item['original_team_name'] = $pick['original_team_name'] ?? null;
                $item['last_owner_team_id'] = $pick['last_owner_team_id'] ?? null;
                $item['last_owner_city'] = $pick['last_owner_city'] ?? null;
                $item['last_owner_name'] = $pick['last_owner_name'] ?? null;
                // swap_type só existe na pick depois do ACEITE; enquanto pendente,
                // quem diz que a pick é SB/SW é o próprio item da troca — mesmo
                // fallback que a listagem de trade de 2 times usa.
                $item['swap_type'] = $pick['swap_type'] ?? null;
                $item['pending_swap_role'] = $item['pick_swap_role'] ?? null;
                $item['pending_swap_pair_id'] = $item['pick_swap_pair_id'] ?? null;
                if ($draftSession && !empty($draftMap)) {
                    $pickWithDraft = applyDraftContextToPick($pick, $draftSession, $draftMap, $sessionSeasonId, $sessionYear, $swapMapMulti);
                    if (!empty($pickWithDraft['draft_pick_number'])) {
                        $item['draft_pick_number'] = $pickWithDraft['draft_pick_number'];
                        $item['draft_pick_position'] = $pickWithDraft['draft_pick_position'] ?? null;
                        $item['draft_round'] = $pickWithDraft['draft_round'] ?? null;
                        $item['draft_session_id'] = $pickWithDraft['draft_session_id'] ?? null;
                    }
                }
            }
        }
        unset($item);
        $trade['items'] = $items;

        // Dá pra remontar? Só no histórico, que é onde o botão existe.
        if ($type === 'history') {
            [$trade['pode_refazer'], $trade['refazer_motivo']] =
                multiTradePodeSerRefeita($pdo, $trade, $items);
        }
    }
    unset($trade);

    echo json_encode(['success' => true, 'trades' => $trades]);
    exit;
}

// POST - Reacoes nas trades gerais
if ($method === 'POST' && ($_GET['action'] ?? '') === 'trade_reaction') {
    $data = json_decode(file_get_contents('php://input'), true);
    $tradeId = (int)($data['trade_id'] ?? 0);
    $tradeType = $data['trade_type'] ?? 'single';
    $action = $data['action'] ?? 'set';
    $emoji = trim((string)($data['emoji'] ?? ''));

    if ($tradeId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'trade_id obrigatorio']);
        exit;
    }
    if (!in_array($tradeType, ['single', 'multi'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Tipo de trade invalido']);
        exit;
    }
    if ($action !== 'remove' && $emoji === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Emoji obrigatorio']);
        exit;
    }

    ensureTradeReactionsTable($pdo);
    ensureTradeReactionsEmojiCollation($pdo);

    if (strlen($emoji) > 16) {
        $emoji = substr($emoji, 0, 16);
    }

    if ($tradeType === 'single') {
        $stmtTrade = $pdo->prepare('SELECT t.status, COALESCE(t.league, tf.league, tt.league) AS league FROM trades t JOIN teams tf ON t.from_team_id = tf.id JOIN teams tt ON t.to_team_id = tt.id WHERE t.id = ?');
        $stmtTrade->execute([$tradeId]);
    } else {
        $stmtTrade = $pdo->prepare('SELECT mt.status, COALESCE(mt.league, creator.league) AS league FROM multi_trades mt JOIN teams creator ON mt.created_by_team_id = creator.id WHERE mt.id = ?');
        $stmtTrade->execute([$tradeId]);
    }
    $tradeRow = $stmtTrade->fetch(PDO::FETCH_ASSOC);
    if (!$tradeRow) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Trade nao encontrada']);
        exit;
    }
    if (($tradeRow['status'] ?? '') !== 'accepted') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Reacoes so em trades aceitas']);
        exit;
    }
    if (!empty($tradeRow['league']) && strtoupper((string)$tradeRow['league']) !== strtoupper((string)$user['league'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Sem permissao para reagir']);
        exit;
    }

    try {
        if ($action === 'remove') {
            $stmtDel = $pdo->prepare('DELETE FROM trade_reactions WHERE trade_id = ? AND trade_type = ? AND user_id = ?');
            $stmtDel->execute([$tradeId, $tradeType, $user['id']]);
        } else {
            $stmtIns = $pdo->prepare('INSERT INTO trade_reactions (trade_id, trade_type, user_id, emoji, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW()) ON DUPLICATE KEY UPDATE emoji = VALUES(emoji), updated_at = NOW()');
            $stmtIns->execute([$tradeId, $tradeType, $user['id'], $emoji]);
        }

        $stmtAgg = $pdo->prepare('SELECT emoji, COUNT(*) AS total FROM trade_reactions WHERE trade_id = ? AND trade_type = ? GROUP BY emoji');
        $stmtAgg->execute([$tradeId, $tradeType]);
        $list = [];
        while ($row = $stmtAgg->fetch(PDO::FETCH_ASSOC)) {
            $list[] = ['emoji' => $row['emoji'], 'count' => (int)$row['total']];
        }

        $stmtMine = $pdo->prepare('SELECT emoji FROM trade_reactions WHERE trade_id = ? AND trade_type = ? AND user_id = ? LIMIT 1');
        $stmtMine->execute([$tradeId, $tradeType, $user['id']]);
        $mineEmoji = $stmtMine->fetchColumn();
        if ($mineEmoji) {
            $found = false;
            foreach ($list as &$it) {
                if ($it['emoji'] === $mineEmoji) {
                    $it['mine'] = true;
                    $found = true;
                    break;
                }
            }
            unset($it);
            if (!$found) {
                $list[] = ['emoji' => $mineEmoji, 'count' => 0, 'mine' => true];
            }
        }

        echo json_encode([
            'success' => true,
            'trade_id' => $tradeId,
            'trade_type' => $tradeType,
            'reactions' => $list
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Erro ao salvar reacao']);
        exit;
    }
}

// POST - Criar trade
if ($method === 'POST' && ($_GET['action'] ?? '') === 'multi_trades') {
    $data = json_decode(file_get_contents('php://input'), true);
    $teams = $data['teams'] ?? [];
    $items = $data['items'] ?? [];
    $notes = trim($data['notes'] ?? '');
    $swapPairsInput = $data['swap_pairs'] ?? [];

    if (!is_array($teams) || count($teams) < 2) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Informe pelo menos 2 times.']);
        exit;
    }

    $teams = array_values(array_unique(array_map('intval', $teams)));
    if (!in_array((int)$teamId, $teams, true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Seu time deve participar da troca.']);
        exit;
    }
    if (count($teams) > 7) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Máximo de 7 times por troca.']);
        exit;
    }
    if (!is_array($items) || count($items) === 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Adicione pelo menos um item na troca.']);
        exit;
    }

    $stmtLeague = $pdo->prepare('SELECT league FROM teams WHERE id = ?');
    $stmtLeague->execute([$teamId]);
    $league = $stmtLeague->fetchColumn();
    if (!$league) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Liga inválida.']);
        exit;
    }
    // RISE e ROOKIE não têm swap: não deixar combinar por escrito na observação
    // nem mandar swap_pairs direto pela API.
    if (!leagueAllowsSwap($league)) {
        if (!empty($swapPairsInput)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Swap de picks não é permitido na liga ' . $league . '.']);
            exit;
        }
        if (noteMentionsSwap($notes)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => swapNotAllowedNoteMessage($league)]);
            exit;
        }
    }
    try {
        $placeholders = implode(',', array_fill(0, count($teams), '?'));
        $stmtTeamsLeague = $pdo->prepare("SELECT id FROM teams WHERE id IN ({$placeholders}) AND league = ?");
        $stmtTeamsLeague->execute([...$teams, $league]);
        $validTeams = $stmtTeamsLeague->fetchAll(PDO::FETCH_COLUMN);
        if (count($validTeams) !== count($teams)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Todos os times precisam estar na mesma liga.']);
            exit;
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Erro ao validar liga dos times.']);
        exit;
    }

    // Todos os envolvidos precisam ter atualizado o elenco da temporada.
    $bloqueioMulti = bloqueioPorElencoDesatualizado($pdo, $teams, $league);
    if ($bloqueioMulti !== null) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $bloqueioMulti]);
        exit;
    }

    foreach ($teams as $tid) {
        if (isTeamTradeBanned($pdo, (int)$tid)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Um dos times está com trades bloqueadas na temporada.']);
            exit;
        }
    }

    try {
        $sendCounts = array_fill_keys($teams, 0);
        $receiveCounts = array_fill_keys($teams, 0);
        $validatedItems = [];

        foreach ($items as $item) {
            $fromTeam = (int)($item['from_team_id'] ?? 0);
            $toTeam = (int)($item['to_team_id'] ?? 0);
            $playerId = isset($item['player_id']) ? (int)$item['player_id'] : null;
            $pickId = isset($item['pick_id']) ? (int)$item['pick_id'] : null;

            if (!$fromTeam || !$toTeam || (!$playerId && !$pickId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Todos os itens precisam ter origem, destino e jogador/pick.']);
                exit;
            }
            if ($fromTeam === $toTeam) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Time de origem e destino não podem ser o mesmo.']);
                exit;
            }
            if (!in_array($fromTeam, $teams, true) || !in_array($toTeam, $teams, true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Todos os itens devem usar times participantes.']);
                exit;
            }

            $sendCounts[$fromTeam]++;
            $receiveCounts[$toTeam]++;

            // Proteção de pick também na multi-trade. Ela caía aqui: o item
            // chegava com pick_protection e este bloco montava o registro sem
            // ela, então numa troca de 3+ times o acordo sumia calado.
            $protMulti = null;
            if ($pickId) {
                $stPk = $pdo->prepare("SELECT id, team_id, original_team_id, season_year, round, protection
                                       FROM picks WHERE id = ?");
                $stPk->execute([$pickId]);
                $pkRow = $stPk->fetch(PDO::FETCH_ASSOC);
                if ($pkRow) {
                    $pedida = $item['pick_protection'] ?? null;
                    $erroProt = protecaoValidarNaTroca($pdo, $pkRow, $pedida, (string)($user['league'] ?? ''));
                    if ($erroProt !== '') {
                        http_response_code(400);
                        echo json_encode(['success' => false, 'error' => $erroProt]);
                        exit;
                    }
                    if (protecaoValida($pedida)) $protMulti = $pedida;
                }
            }

            $validatedItems[] = [
                'from_team_id' => $fromTeam,
                'to_team_id' => $toTeam,
                'player_id' => $playerId,
                'pick_id' => $pickId,
                'pick_protection' => $protMulti,
            ];
        }

        foreach ($teams as $tid) {
            if (($sendCounts[$tid] ?? 0) === 0 || ($receiveCounts[$tid] ?? 0) === 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Todos os times devem enviar e receber pelo menos um item.']);
                exit;
            }
        }

        /* ── Yan Rule / Stepien na troca de 3+ TIMES ──────────────────────
           A conferência existia só na troca de dois times, nos dois caminhos
           dela (propor e aceitar) — a múltipla passava direto. O Tiago
           (Wizards, ROOKIE) achou em 12/10/2026: montou uma tripla em que o
           Detroit Pistons dava a própria de 2033 e a de 2035, ficando sem 1ª
           rodada em 2033 e 2034 seguidos, e o app deixou enviar.

           Aqui é mais trabalhoso que na de dois times porque não há "oferta"
           e "pedido": cada item diz de onde sai e pra onde vai, então o que
           cada time perde e ganha é somado item a item. Mas a conta é a
           mesma, e quem responde é a mesma função.
           @see backend/stepien.php */
        require_once dirname(__DIR__) . '/backend/stepien.php';
        if (stepienLigaUsa($league)) {
            $saemPorTime = $entramPorTime = [];
            foreach ($validatedItems as $it) {
                if (empty($it['pick_id'])) continue;
                $saemPorTime[(int)$it['from_team_id']][]   = (int)$it['pick_id'];
                $entramPorTime[(int)$it['to_team_id']][]   = (int)$it['pick_id'];
            }

            $stNomes = $pdo->prepare("SELECT id, TRIM(CONCAT(COALESCE(city,''),' ',name)) AS nome
                                        FROM teams WHERE id IN (" . implode(',', array_fill(0, count($teams), '?')) . ")");
            $stNomes->execute($teams);
            $nomes = [];
            foreach ($stNomes->fetchAll(PDO::FETCH_ASSOC) as $r) $nomes[(int)$r['id']] = $r['nome'];

            foreach ($teams as $tid) {
                $tid = (int)$tid;
                $erroStepien = stepienConferir($pdo, $league, $tid,
                    $saemPorTime[$tid] ?? [], $entramPorTime[$tid] ?? [],
                    $tid === (int)$teamId ? 'Seu time' : ($nomes[$tid] ?? 'Um dos times'));
                if ($erroStepien !== null) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => $erroStepien]);
                    exit;
                }
            }
        }

        try {
            $swapMapMulti = normalizeSwapPairsMulti($pdo, $validatedItems, $swapPairsInput);
        } catch (Exception $e) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            exit;
        }

        if (!areTradesEnabled($pdo, $league)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => TRADES_LOCKED_MSG]);
            exit;
        }

        $pdo->beginTransaction();

        // Ciclo da liga no momento da troca (usado pra "Trades por Ciclo" no
        // histórico do time). current_cycle é sincronizado por liga, então
        // qualquer time participante serve de referência.
        if (!columnExists($pdo, 'multi_trades', 'cycle')) {
            $pdo->exec('ALTER TABLE multi_trades ADD COLUMN cycle INT NULL AFTER league');
        }
        $stmtCycle = $pdo->prepare('SELECT current_cycle FROM teams WHERE id = ?');
        $stmtCycle->execute([$teamId]);
        $tradeCycle = $stmtCycle->fetchColumn();
        $tradeCycle = $tradeCycle !== false ? (int)$tradeCycle : null;

        /* EDITAR UMA MÚLTIPLA É CRIAR A NOVA E CANCELAR A VELHA.
           A troca de dois times já fazia isso por `modify_trade_id`; a
           múltipla não tinha equivalente porque o Editar dela vivia num modal
           que regravava a mesma linha. Agora que o Editar abre a Trade
           Machine (@see preencherDaMultipla), o envio é sempre uma proposta
           nova — e sem cancelar a anterior as duas ficariam pendentes lado a
           lado, pedindo os mesmos jogadores.

           Só o criador, e só enquanto ninguém aceitou: as mesmas duas travas
           que o botão Editar já respeitava na tela. */
        $modificaMulti = isset($data['modify_multi_trade_id']) ? (int)$data['modify_multi_trade_id'] : 0;
        if ($modificaMulti > 0) {
            $stOld = $pdo->prepare("SELECT created_by_team_id, status,
                                           (SELECT COUNT(*) FROM multi_trade_teams
                                             WHERE trade_id = ? AND accepted_at IS NOT NULL) AS aceites
                                      FROM multi_trades WHERE id = ?");
            $stOld->execute([$modificaMulti, $modificaMulti]);
            $velha = $stOld->fetch(PDO::FETCH_ASSOC);
            if (!$velha || (int)$velha['created_by_team_id'] !== (int)$teamId
                    || ($velha['status'] ?? '') !== 'pending' || (int)$velha['aceites'] > 0) {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false,
                    'error' => 'Essa troca não pode mais ser editada — alguém já respondeu, ou ela não é sua.']);
                exit;
            }
            $pdo->prepare("UPDATE multi_trades SET status = 'cancelled' WHERE id = ? AND status = 'pending'")
                ->execute([$modificaMulti]);
        }

        $stmtTrade = $pdo->prepare('INSERT INTO multi_trades (league, created_by_team_id, notes, cycle) VALUES (?, ?, ?, ?)');
        $stmtTrade->execute([$league, $teamId, $notes, $tradeCycle]);
        $tradeId = (int)$pdo->lastInsertId();

        $stmtTeam = $pdo->prepare('INSERT INTO multi_trade_teams (trade_id, team_id) VALUES (?, ?)');
        foreach ($teams as $tid) {
            $stmtTeam->execute([$tradeId, $tid]);
        }

        $hasPickProtectionCol = columnExists($pdo, 'multi_trade_items', 'pick_protection');
        $hasMultiItemValueCol = columnExists($pdo, 'multi_trade_items', 'item_value');
        $hasMultiPickSwapCols = columnExists($pdo, 'multi_trade_items', 'pick_swap_role') && columnExists($pdo, 'multi_trade_items', 'pick_swap_pair_id');
        $ovrCol = playerOvrColumn($pdo);

        $itemColumns = ['trade_id', 'from_team_id', 'to_team_id', 'player_id', 'pick_id', 'pick_protection', 'player_name', 'player_position', 'player_age', 'player_ovr'];
        $itemPlaceholders = array_fill(0, count($itemColumns), '?');
        if ($hasMultiPickSwapCols) {
            $itemColumns[] = 'pick_swap_role';
            $itemColumns[] = 'pick_swap_pair_id';
            $itemPlaceholders[] = '?';
            $itemPlaceholders[] = '?';
        }
        if ($hasMultiItemValueCol) {
            $itemColumns[] = 'item_value';
            $itemPlaceholders[] = '?';
        }
        $stmtItem = $pdo->prepare('INSERT INTO multi_trade_items (' . implode(', ', $itemColumns) . ') VALUES (' . implode(', ', $itemPlaceholders) . ')');

        foreach ($validatedItems as $item) {
            $fromTeam = (int)$item['from_team_id'];
            $toTeam = (int)$item['to_team_id'];
            $playerId = $item['player_id'] ? (int)$item['player_id'] : null;
            $pickId = $item['pick_id'] ? (int)$item['pick_id'] : null;

            if ($playerId) {
                $stmtOwner = $pdo->prepare('SELECT team_id FROM players WHERE id = ?');
                $stmtOwner->execute([$playerId]);
                $ownerId = (int)($stmtOwner->fetchColumn() ?: 0);
                if ($ownerId !== $fromTeam) {
                    throw new Exception('Jogador não pertence ao time informado.');
                }
            }
            if ($pickId) {
                if (isTeamPickTradeBanned($pdo, (int)$fromTeam)) {
                    throw new Exception('Um dos times está bloqueado de usar picks em trades.');
                }
                $stmtOwner = $pdo->prepare('SELECT team_id, swap_locked, swap_type FROM picks WHERE id = ?');
                $stmtOwner->execute([$pickId]);
                $pickRow = $stmtOwner->fetch(PDO::FETCH_ASSOC) ?: [];
                $ownerId = (int)($pickRow['team_id'] ?? 0);
                if ($ownerId !== $fromTeam) {
                    throw new Exception('Pick não pertence ao time informado.');
                }
                if (!empty($pickRow['swap_locked']) && empty($pickRow['swap_type'])) {
                    throw new Exception('Uma das picks está travada para swap e não pode ser negociada.');
                }
                if (isPickLastYearOfSprint($pdo, $pickId)) {
                    throw new Exception('A pick do último ano do sprint não pode ser negociada.');
                }
            }

            $playerName = null;
            $playerPosition = null;
            $playerAge = null;
            $playerOvr = null;
            if ($playerId) {
                $stmtP = $pdo->prepare("SELECT name, position, age, {$ovrCol} AS ovr FROM players WHERE id = ?");
                $stmtP->execute([$playerId]);
                $p = $stmtP->fetch(PDO::FETCH_ASSOC) ?: [];
                $playerName = $p['name'] ?? null;
                $playerPosition = $p['position'] ?? null;
                $playerAge = $p['age'] ?? null;
                $playerOvr = $p['ovr'] ?? null;
            }
            $multiItemValue = null;
            if ($hasMultiItemValueCol) {
                if ($playerId) {
                    $multiItemValue = calcTradeItemValue(
                        $playerOvr !== null ? (int)$playerOvr : null,
                        $playerAge !== null ? (int)$playerAge : null
                    );
                } elseif ($pickId) {
                    try {
                        $svr = $pdo->prepare('SELECT round FROM picks WHERE id = ?');
                        $svr->execute([$pickId]);
                        $multiItemValue = calcTradeItemValue(null, null, (int)($svr->fetchColumn() ?: 2));
                    } catch (Exception $e) { $multiItemValue = null; }
                }
            }
            // A proteção combinada, e não null fixo: o `? null : null` de antes
            // era a coluna sendo preenchida com nada, sempre.
            $execParams = [$tradeId, $fromTeam, $toTeam, $playerId, $pickId,
                           $hasPickProtectionCol ? ($item['pick_protection'] ?? null) : null,
                           $playerName, $playerPosition, $playerAge, $playerOvr];
            if ($hasMultiPickSwapCols) {
                $swapInfo = $pickId ? ($swapMapMulti[$pickId] ?? null) : null;
                $execParams[] = $swapInfo['role'] ?? null;
                $execParams[] = $swapInfo['pair_id'] ?? null;
            }
            if ($hasMultiItemValueCol) $execParams[] = $multiItemValue;
            $stmtItem->execute($execParams);
        }

        $pdo->commit();
        try {
            sendMultiTradeWebhook($pdo, (int)$tradeId, 'trade_created');
        } catch (Exception $e) {
            error_log('[multi-trade-webhook] exception trade_id=' . $tradeId . ' msg=' . $e->getMessage());
        }
        sendMultiTradePush($pdo, (int)$tradeId);
        echo json_encode(['success' => true, 'trade_id' => $tradeId]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        /* O motivo ia só pro JSON genérico e se perdia: quem investigasse
           tinha "Erro ao criar troca múltipla" e mais nada. */
        error_log('[multi-trade] criar: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Erro ao criar troca múltipla']);
    }
    exit;
}

if ($method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    
    $toTeamId = $data['to_team_id'] ?? null;
    $offerPlayers = $data['offer_players'] ?? [];
    $offerPicks = normalizePickPayloadList($data['offer_picks'] ?? []);
    $requestPlayers = $data['request_players'] ?? [];
    $requestPicks = normalizePickPayloadList($data['request_picks'] ?? []);
    $notes = $data['notes'] ?? '';
    $swapPairs = $data['swap_pairs'] ?? [];
    $swapMap = [];
    $counterTradeId = isset($data['counter_to_trade_id']) ? (int)$data['counter_to_trade_id'] : null;
    $counterTrade = null;
    $modifyTradeId = isset($data['modify_trade_id']) ? (int)$data['modify_trade_id'] : null;
    $modifyTrade = null;
    
    if (!$toTeamId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Time destino não informado']);
        exit;
    }

    if (isTeamTradeBanned($pdo, (int)$teamId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Seu time está com trades bloqueadas nesta temporada.']);
        exit;
    }
    
    // Verificar se há algo para trocar
    if (empty($offerPlayers) && empty($offerPicks)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Você precisa oferecer algo']);
        exit;
    }
    
    if (empty($requestPlayers) && empty($requestPicks)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Você precisa pedir algo em troca']);
        exit;
    }

    if (!empty($offerPicks) && isTeamPickTradeBanned($pdo, (int)$teamId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Seu time está bloqueado de usar picks em trades.']);
        exit;
    }
    
    // Buscar o time para obter a liga
    $stmtTeamLeague = $pdo->prepare('SELECT league, city, name FROM teams WHERE id = ?');
    $stmtTeamLeague->execute([$teamId]);
    $teamData = $stmtTeamLeague->fetch();
    
    if (!$teamData) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Time não encontrado']);
        exit;
    }

    if ($counterTradeId) {
        $stmtCounter = $pdo->prepare('SELECT * FROM trades WHERE id = ?');
        $stmtCounter->execute([$counterTradeId]);
        $counterTrade = $stmtCounter->fetch(PDO::FETCH_ASSOC);
        if (!$counterTrade) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Trade original não encontrada para contraproposta']);
            exit;
        }
        if ((int)$counterTrade['to_team_id'] !== (int)$teamId) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Você não pode fazer contraproposta para esta trade']);
            exit;
        }
        if ($counterTrade['status'] !== 'pending') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'A trade original não está mais pendente']);
            exit;
        }
        if ((int)$counterTrade['from_team_id'] !== (int)$toTeamId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Selecione o mesmo time da proposta original para contrapropor']);
            exit;
        }
    }

    if ($modifyTradeId) {
        $stmtModify = $pdo->prepare('SELECT * FROM trades WHERE id = ?');
        $stmtModify->execute([$modifyTradeId]);
        $modifyTrade = $stmtModify->fetch(PDO::FETCH_ASSOC);
        if (!$modifyTrade) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Trade original não encontrada para modificar']);
            exit;
        }
        if ((int)$modifyTrade['from_team_id'] !== (int)$teamId) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Você não pode modificar esta trade']);
            exit;
        }
        if ($modifyTrade['status'] !== 'pending') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'A trade original não está mais pendente']);
            exit;
        }
        if ((int)$modifyTrade['to_team_id'] !== (int)$toTeamId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Selecione o mesmo time da proposta original para modificar']);
            exit;
        }
    }

    // Validar liga do time alvo
    $stmtTargetTeam = $pdo->prepare('SELECT id, league FROM teams WHERE id = ?');
    $stmtTargetTeam->execute([$toTeamId]);
    $targetTeamData = $stmtTargetTeam->fetch(PDO::FETCH_ASSOC);
    if (!$targetTeamData) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Time alvo não encontrado']);
        exit;
    }

    if (isTeamTradeBanned($pdo, (int)$targetTeamData['id'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'O time alvo está com trades bloqueadas nesta temporada.']);
        exit;
    }

    if (!empty($requestPicks) && isTeamPickTradeBanned($pdo, (int)$targetTeamData['id'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'O time alvo está bloqueado de usar picks em trades.']);
        exit;
    }

    // Os dois lados precisam ter atualizado o elenco da temporada.
    $bloqueio = bloqueioPorElencoDesatualizado($pdo, [$teamId, $targetTeamData['id']], $teamData['league'] ?? null);
    if ($bloqueio !== null) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $bloqueio]);
        exit;
    }
    if ($targetTeamData['league'] !== $teamData['league']) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Só é possível propor trades entre times da mesma liga']);
        exit;
    }

    // RISE e ROOKIE não têm swap de picks
    if (!leagueAllowsSwap($teamData['league'] ?? null)) {
        if (!empty($swapPairs)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Swap de picks não é permitido na liga ' . ($teamData['league'] ?? '') . '.']);
            exit;
        }
        if (noteMentionsSwap($notes)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => swapNotAllowedNoteMessage($teamData['league'] ?? null)]);
            exit;
        }
    }

    try {
        $swapMap = normalizeSwapPairs($pdo, $offerPicks, $requestPicks, $swapPairs);
    } catch (Exception $e) {
        // A mensagem vai inteira pra tela. normalizeSwapPairs() foi escrita
        // pra explicar o motivo exato — "picks de swap precisam ser do mesmo
        // ano", "só existe swap em pick de 1ª rodada", "pick já está travada"
        // — e tudo isso era jogado fora aqui, virando "Erro interno do
        // servidor". Quem montava um swap errado via uma mensagem de falha do
        // sistema, sem nenhuma pista do que corrigir; e como não parecia culpa
        // da trade, tentava de novo igual.
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }

    if (!areTradesEnabled($pdo, $teamData['league'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => TRADES_LOCKED_MSG]);
        exit;
    }

    $maxTrades = getTeamMaxTrades($pdo, (int)$teamId, $teamData['league'], 10);

    $tradesUsed = getTeamTradesUsed($pdo, (int)$teamId);
    if ($tradesUsed >= $maxTrades) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => "Limite de {$maxTrades} trades aceitas por temporada atingido"]);
        exit;
    }

    // Validar posse das picks dos dois lados.
    //
    // Os dois blocos eram cópias que só mudavam a mensagem; a proteção de
    // pick entrou como terceira regra e seria a terceira duplicata. Agora é
    // um laço só, com o rótulo do lado no texto.
    $ligaDaTroca = (string)($user['league'] ?? '');
    $stmtPickOwner = $pdo->prepare('SELECT id, team_id, original_team_id, season_year, round,
                                           swap_locked, swap_type, protection
                                    FROM picks WHERE id = ? AND team_id = ?');
    foreach ([['oferecer', $offerPicks, (int)$teamId, 'oferecidas'],
              ['pedir',    $requestPicks, (int)$toTeamId, 'solicitadas']] as [$verbo, $lista, $donoEsperado, $adj]) {
        foreach ($lista as $pickEntry) {
            $pickId = (int)($pickEntry['id'] ?? 0);
            if ($pickId <= 0) continue;

            $stmtPickOwner->execute([$pickId, $donoEsperado]);
            $pickRow = $stmtPickOwner->fetch(PDO::FETCH_ASSOC);
            if (!$pickRow) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => $verbo === 'oferecer'
                    ? 'Você só pode oferecer picks que pertencem ao seu time'
                    : 'Só é possível pedir picks que pertencem ao time alvo']);
                exit;
            }
            if (!empty($pickRow['swap_locked']) && empty($pickRow['swap_type'])) {
                http_response_code(400);
                echo json_encode(['success' => false,
                    'error' => "Uma das picks {$adj} está travada para swap e não pode ser negociada"]);
                exit;
            }
            /* Pick perdida por punição continua na tabela — é assim que ela
               aparece como PUNIDO no draft em vez de sumir —, mas não é mais
               patrimônio de ninguém. Sem esta trava, o time venderia a pick
               que já perdeu. */
            if (punicaoPickPerdida($pdo, $pickId)) {
                http_response_code(400);
                echo json_encode(['success' => false,
                    'error' => "Uma das picks {$adj} foi perdida por punição e não pode ser negociada"]);
                exit;
            }
            if (isPickLastYearOfSprint($pdo, $pickId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'A pick do último ano do sprint não pode ser negociada.']);
                exit;
            }
            $erroProt = protecaoValidarNaTroca($pdo, $pickRow, $pickEntry['protection'] ?? null, $ligaDaTroca);
            if ($erroProt !== '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => $erroProt]);
                exit;
            }
        }
    }
    
    /* ── Yan Rule / Stepien: dois anos seguidos sem 1ª rodada ──────────────
       Só na ROOKIE, cujo edital (art. 31) escreve a regra nesses termos. Vale
       pros DOIS lados: quem oferece pick e quem tem pick pedida ficam ambos
       com menos escolhas depois da troca. @see backend/stepien.php */
    require_once dirname(__DIR__) . '/backend/stepien.php';
    if (stepienLigaUsa($ligaDaTroca)) {
        $idsDe = fn(array $lista) => array_values(array_filter(array_map(
            static fn($p) => (int)($p['id'] ?? 0), $lista)));
        $picksOferecidas = $idsDe($offerPicks);
        $picksPedidas    = $idsDe($requestPicks);

        $stNomeAlvo = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(city,''),' ',name)) FROM teams WHERE id = ?");
        $stNomeAlvo->execute([(int)$toTeamId]);
        $nomeAlvo = (string)($stNomeAlvo->fetchColumn() ?: 'O outro time');

        foreach ([
            [(int)$teamId,   $picksOferecidas, $picksPedidas,    'Seu time'],
            [(int)$toTeamId, $picksPedidas,    $picksOferecidas, $nomeAlvo],
        ] as [$tid, $saem, $entram, $rotulo]) {
            $erroStepien = stepienConferir($pdo, $ligaDaTroca, $tid, $saem, $entram, $rotulo);
            if ($erroStepien !== null) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => $erroStepien]);
                exit;
            }
        }
    }

    // ── Casamento salarial (120%) ────────────────────────────────────────────
    // A regra existia só no navegador (js/trades.js desabilita o botão). Quem
    // chamasse a API direto — ou com a página desatualizada — passava uma troca
    // ilegal sem resistência nenhuma. Espelha checarMatch120() do front: vale só
    // no modo salário, e as picks pesam pelos valores de CAP_PICK_TRADE_VALUE.
    require_once dirname(__DIR__) . '/backend/salary_cap.php';
    try {
        $stmtModo = $pdo->prepare('SELECT cap_mode, cap_max FROM league_settings WHERE league = ?');
        $stmtModo->execute([$teamData['league']]);
        $cfgLiga = $stmtModo->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e) {
        $cfgLiga = [];
    }

    if (($cfgLiga['cap_mode'] ?? 'ovr_sum') === 'salary') {
        // O salário que vale na troca é o total_salary do resumo de cap
        // (base + bônus de prêmio) — a MESMA fonte do simulador em api/cap.php.
        // Somar cap_flex aqui inflaria os números e barraria troca legal.
        $salarioDosJogadores = function (array $ids, array $resumo): int {
            $ids = array_map('intval', $ids);
            $total = 0;
            foreach (($resumo['roster'] ?? []) as $p) {
                if (in_array((int)$p['id'], $ids, true)) $total += (int)$p['total_salary'];
            }
            return $total;
        };
        /*
         * A escolha do draft aberto pesa a rookie scale da POSIÇÃO dela, e não
         * o número plano da rodada — é o salário que o calouro vai assinar.
         * A posição vem de draft_order, ligada pela mesma tripla (origem,
         * rodada, ano) que o resto do sistema usa; pick de ano futuro não
         * casa com vaga nenhuma e cai no valor plano, que é o certo pra ela.
         */
        $salarioDasPicks = function (array $picks) use ($pdo): int {
            $ids = array_values(array_filter(array_map(fn($x) => (int)($x['id'] ?? 0), $picks)));
            if (!$ids) return 0;
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT p.id, p.round, p.original_team_id, p.season_year, p.team_id
                                   FROM picks p WHERE p.id IN ($ph)");
            $st->execute($ids);
            $linhas = $st->fetchAll(PDO::FETCH_ASSOC);

            // Uma consulta de posição por liga, não por pick.
            $posDe = [];
            foreach ($linhas as $l) {
                $liga = $pdo->prepare("SELECT league FROM teams WHERE id = ?");
                $liga->execute([(int)$l['original_team_id']]);
                $lg = (string)$liga->fetchColumn();
                if ($lg === '') continue;
                if (!array_key_exists($lg, $posDe)) {
                    $aberto = draftAbertoDaLiga($pdo, $lg);
                    $posDe[$lg] = $aberto ?: null;
                }
            }

            $total = 0;
            foreach ($linhas as $l) {
                $pos = null;
                foreach ($posDe as $aberto) {
                    if (!$aberto || (int)$aberto['ano'] !== (int)$l['season_year']) continue;
                    $q = $pdo->prepare("SELECT pick_position FROM draft_order
                                         WHERE draft_session_id = ? AND original_team_id = ? AND round = ?
                                         LIMIT 1");
                    $q->execute([(int)$aberto['id'], (int)$l['original_team_id'], (int)$l['round']]);
                    $v = $q->fetchColumn();
                    if ($v !== false) { $pos = (int)$v; break; }
                }
                $total += capValorDaPickNaTroca((int)$l['round'], $pos);
            }
            return $total;
        };

        $resumoMeu   = getTeamCapSummary($pdo, (int)$teamId);
        $resumoOutro = getTeamCapSummary($pdo, (int)$toTeamId);

        // ── Pick conta pros DOIS lados ─────────────────────────────────────
        //
        // Regra da liga de 14/08/2026: 1ª rodada vale 5M e 2ª vale 2M, no envia
        // E no recebe. Antes a pick só contava pra quem enviava, o que a
        // transformava em moeda de graça: dava pra receber quatro picks de 1ª
        // sem que nada disso pesasse no limite de quem recebia.
        //
        // Efeito colateral aceito: reconstrução via picks ficou mais apertada.
        // Quem entrega um jovem de 4M e recebe 2 picks de 1ª (10M) agora estoura
        // o limite de 4,8M — precisa somar mais salário do lado dele.
        //
        // Exceção: troca SÓ de picks não passa pela regra. Sem jogador nenhum,
        // nenhuma folha muda, e a regra dos 120% só barraria coisa legítima —
        // 2 picks de 1ª por 1 de 1ª, ou mandar pick sem pedir nada em troca.
        $meusJogadores   = $salarioDosJogadores($offerPlayers, $resumoMeu);
        $minhasPicks     = $salarioDasPicks($offerPicks);
        $jogadoresDele   = $salarioDosJogadores($requestPlayers, $resumoOutro);
        $picksDele       = $salarioDasPicks($requestPicks);

        $envia  = $meusJogadores + $minhasPicks;
        $recebe = $jogadoresDele + $picksDele;

        $temJogador = ($meusJogadores + $jogadoresDele) > 0;

        if ($temJogador && ($envia > 0 || $recebe > 0)) {
            $capMax = (int)($cfgLiga['cap_max'] ?? 0);
            // Cada lado manda jogadores + picks e recebe jogadores + picks.
            $lados = [
                [$envia,  $recebe, 'Você'],
                [$recebe, $envia,  'O outro time'],
            ];
            foreach ($lados as [$e, $r, $quem]) {
                $chk = checkTradeSalaryMatch(0, $capMax, $e, $r);
                if (empty($chk['ok'])) {
                    // A saída vem SEMPRE na mesma moeda: quanto ESTE GM precisa
                    // enviar. Dizer só qual lado estourou fazia ele corrigir pro
                    // lado errado e a violação pular pro outro time.
                    $faixa = tradeFaixaDeEnvio($recebe);
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' =>
                        "Troca barrada pela regra dos " . CAP_TRADE_MATCH_PCT . "%: {$quem} receberia {$r}M enviando {$e}M. "
                        . "Pra fechar, pedindo {$recebe}M você precisa enviar entre {$faixa['min']}M e {$faixa['max']}M — está enviando {$envia}M."]);
                    exit;
                }
            }
        }
    }

    try {
    $pdo->beginTransaction();

        // Criar trade (sem coluna cycle - ela é opcional)
    // Definir ciclo atual do time proponente, quando disponível
    $cycle = null;
    try {
        $stmtCycle = $pdo->prepare('SELECT current_cycle FROM teams WHERE id = ?');
        $stmtCycle->execute([$teamId]);
        $cycleVal = $stmtCycle->fetchColumn();
        if ($cycleVal !== false && $cycleVal !== null) {
            $cycle = (int)$cycleVal;
        }
    } catch (Exception $e) {}

    // Ano da temporada em andamento. A coluna é NOT NULL sem default: num MySQL
    // em modo estrito o INSERT sem ela falha e a troca não sai (virava um
    // "Erro ao criar trade" sem rastro). Sem modo estrito gravava 0 — o que
    // deixava a coluna e o índice idx_trade_season inúteis.
    $seasonYear = (int)date('Y');
    try {
        $stmtAno = $pdo->prepare("SELECT year FROM seasons
                                  WHERE league = ? AND status <> 'completed'
                                  ORDER BY created_at DESC LIMIT 1");
        $stmtAno->execute([$teamData['league']]);
        $anoVal = $stmtAno->fetchColumn();
        if ($anoVal) $seasonYear = (int)$anoVal;
    } catch (Exception $e) {}

    // Inserir com coluna cycle se existir
    $hasCycleCol = false;
    try {
        $hasCycleCol = (bool)$pdo->query("SHOW COLUMNS FROM trades LIKE 'cycle'")->fetch();
    } catch (Exception $e) {}

    if ($hasCycleCol) {
        $stmtTrade = $pdo->prepare('INSERT INTO trades (from_team_id, to_team_id, league, season_year, cycle, notes) VALUES (?, ?, ?, ?, ?, ?)');
        $stmtTrade->execute([$teamId, $toTeamId, $teamData['league'], $seasonYear, $cycle, $notes]);
    } else {
        $stmtTrade = $pdo->prepare('INSERT INTO trades (from_team_id, to_team_id, league, season_year, notes) VALUES (?, ?, ?, ?, ?)');
        $stmtTrade->execute([$teamId, $toTeamId, $teamData['league'], $seasonYear, $notes]);
    }
        $tradeId = $pdo->lastInsertId();
        
        // Adicionar itens oferecidos
        // Preparar inserção de itens com snapshot de jogador e proteção de pick, quando disponível
        $hasSnapshot = columnExists($pdo, 'trade_items', 'player_name');
        $hasPickProtectionCol = columnExists($pdo, 'trade_items', 'pick_protection');
        $hasPickSwapCols = columnExists($pdo, 'trade_items', 'pick_swap_role') && columnExists($pdo, 'trade_items', 'pick_swap_pair_id');
        $ovrCol = playerOvrColumn($pdo);

        $columns = ['trade_id', 'player_id', 'pick_id', 'from_team'];
        $placeholders = ['?', '?', '?', '?'];
        if ($hasSnapshot) {
            $columns = array_merge($columns, ['player_name', 'player_position', 'player_age', 'player_ovr']);
            $placeholders = array_merge($placeholders, ['?', '?', '?', '?']);
        }
        if ($hasPickProtectionCol) {
            $columns[] = 'pick_protection';
            $placeholders[] = '?';
        }
        if ($hasPickSwapCols) {
            $columns[] = 'pick_swap_role';
            $columns[] = 'pick_swap_pair_id';
            $placeholders[] = '?';
            $placeholders[] = '?';
        }
        $hasItemValueCol = columnExists($pdo, 'trade_items', 'item_value');
        if ($hasItemValueCol) {
            $columns[] = 'item_value';
            $placeholders[] = '?';
        }

        $sqlItem = 'INSERT INTO trade_items (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')';
        $stmtItem = $pdo->prepare($sqlItem);
        
        foreach ($offerPlayers as $playerId) {
            $playerId = (int)$playerId;
            $params = [$tradeId, $playerId, null, 1];
            $p = [];
            if ($hasSnapshot) {
                $stmtP = $pdo->prepare("SELECT id, name, position, {$ovrCol} AS ovr, age FROM players WHERE id = ?");
                $stmtP->execute([$playerId]);
                $p = $stmtP->fetch(PDO::FETCH_ASSOC) ?: [];
                $params[] = $p['name'] ?? null;
                $params[] = $p['position'] ?? null;
                $params[] = isset($p['age']) ? (int)$p['age'] : null;
                $params[] = isset($p['ovr']) ? (int)$p['ovr'] : null;
            }
            if ($hasPickProtectionCol) {
                $params[] = null;
            }
            if ($hasPickSwapCols) {
                $params[] = null;
                $params[] = null;
            }
            if ($hasItemValueCol) {
                if (empty($p) || !isset($p['ovr'])) {
                    try { $sv = $pdo->prepare("SELECT {$ovrCol} AS ovr, age FROM players WHERE id = ?"); $sv->execute([$playerId]); $p = $sv->fetch(PDO::FETCH_ASSOC) ?: []; } catch (Exception $e) {}
                }
                $params[] = calcTradeItemValue(isset($p['ovr']) ? (int)$p['ovr'] : null, isset($p['age']) ? (int)$p['age'] : null);
            }
            $stmtItem->execute($params);
        }
        
        foreach ($offerPicks as $pickEntry) {
            $pickId = (int)($pickEntry['id'] ?? 0);
            if ($pickId <= 0) {
                continue;
            }
            $params = [$tradeId, null, $pickId, 1];
            if ($hasSnapshot) {
                $params[] = null;
                $params[] = null;
                $params[] = null;
                $params[] = null;
            }
            if ($hasPickProtectionCol) {
                $params[] = $pickEntry['protection'] ?? null;
            }
            if ($hasPickSwapCols) {
                $swapInfo = $swapMap[$pickId] ?? null;
                $params[] = $swapInfo['role'] ?? null;
                $params[] = $swapInfo['pair_id'] ?? null;
            }
            if ($hasItemValueCol) {
                try { $svr = $pdo->prepare('SELECT round FROM picks WHERE id = ?'); $svr->execute([$pickId]); $params[] = calcTradeItemValue(null, null, (int)($svr->fetchColumn() ?: 2)); } catch (Exception $e) { $params[] = null; }
            }
            $stmtItem->execute($params);
        }
        
        // Adicionar itens pedidos
        foreach ($requestPlayers as $playerId) {
            $playerId = (int)$playerId;
            $params = [$tradeId, $playerId, null, 0];
            $p = [];
            if ($hasSnapshot) {
                $stmtP = $pdo->prepare("SELECT id, name, position, {$ovrCol} AS ovr, age FROM players WHERE id = ?");
                $stmtP->execute([$playerId]);
                $p = $stmtP->fetch(PDO::FETCH_ASSOC) ?: [];
                $params[] = $p['name'] ?? null;
                $params[] = $p['position'] ?? null;
                $params[] = isset($p['age']) ? (int)$p['age'] : null;
                $params[] = isset($p['ovr']) ? (int)$p['ovr'] : null;
            }
            if ($hasPickProtectionCol) {
                $params[] = null;
            }
            if ($hasPickSwapCols) {
                $params[] = null;
                $params[] = null;
            }
            if ($hasItemValueCol) {
                if (empty($p) || !isset($p['ovr'])) {
                    try { $sv = $pdo->prepare("SELECT {$ovrCol} AS ovr, age FROM players WHERE id = ?"); $sv->execute([$playerId]); $p = $sv->fetch(PDO::FETCH_ASSOC) ?: []; } catch (Exception $e) {}
                }
                $params[] = calcTradeItemValue(isset($p['ovr']) ? (int)$p['ovr'] : null, isset($p['age']) ? (int)$p['age'] : null);
            }
            $stmtItem->execute($params);
        }
        
        foreach ($requestPicks as $pickEntry) {
            $pickId = (int)($pickEntry['id'] ?? 0);
            if ($pickId <= 0) {
                continue;
            }
            $params = [$tradeId, null, $pickId, 0];
            if ($hasSnapshot) {
                $params[] = null;
                $params[] = null;
                $params[] = null;
                $params[] = null;
            }
            if ($hasPickProtectionCol) {
                $params[] = $pickEntry['protection'] ?? null;
            }
            if ($hasPickSwapCols) {
                $swapInfo = $swapMap[$pickId] ?? null;
                $params[] = $swapInfo['role'] ?? null;
                $params[] = $swapInfo['pair_id'] ?? null;
            }
            if ($hasItemValueCol) {
                try { $svr = $pdo->prepare('SELECT round FROM picks WHERE id = ?'); $svr->execute([$pickId]); $params[] = calcTradeItemValue(null, null, (int)($svr->fetchColumn() ?: 2)); } catch (Exception $e) { $params[] = null; }
            }
            $stmtItem->execute($params);
        }

        if ($counterTrade) {
            $counterNote = trim($notes) !== '' ? trim($notes) : 'Contraproposta enviada.';
            $counterNote .= ' Nova proposta #' . $tradeId;
            $stmtCounterUpdate = $pdo->prepare('UPDATE trades SET status = ?, response_notes = ? WHERE id = ?');
            $stmtCounterUpdate->execute(['countered', $counterNote, $counterTradeId]);
        }

        if ($modifyTrade) {
            // Cancela a proposta antiga só agora, na mesma transação da nova — se
            // algo acima falhar, a original continua pendente em vez de sumir.
            $stmtModifyUpdate = $pdo->prepare('UPDATE trades SET status = ? WHERE id = ?');
            $stmtModifyUpdate->execute(['cancelled', $modifyTradeId]);
        }

        $pdo->commit();
        try {
            sendTradeWebhook($pdo, (int)$tradeId, 'trade_created');
        } catch (Exception $e) {
            error_log('[trade-webhook] exception trade_id=' . $tradeId . ' msg=' . $e->getMessage());
        }
        sendTradePush($pdo, (int)$tradeId, 'trade_created');
        echo json_encode(['success' => true, 'trade_id' => $tradeId]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        // Sem este log, uma proposta recusada virava "Erro ao criar trade" sem
        // deixar rastro nenhum — impossível descobrir o motivo em produção.
        error_log('[trades.php:criar] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        echo json_encode(['success' => false, 'error' => 'Erro ao criar trade']);
    }
    exit;
}

// PUT - Editar trade múltipla (somente se nenhum time ainda aceitou)
if ($method === 'PUT' && ($_GET['action'] ?? '') === 'edit_multi_trade') {
    $data   = json_decode(file_get_contents('php://input'), true);
    $tradeId = (int)($data['trade_id'] ?? 0);
    $teams   = array_unique(array_map('intval', $data['teams'] ?? []));
    $items   = $data['items'] ?? [];
    $notes   = trim($data['notes'] ?? '');

    if (!$tradeId || count($teams) < 2 || count($items) === 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Dados inválidos']);
        exit;
    }

    $stmtTrade = $pdo->prepare('SELECT * FROM multi_trades WHERE id = ?');
    $stmtTrade->execute([$tradeId]);
    $trade = $stmtTrade->fetch(PDO::FETCH_ASSOC);
    if (!$trade) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Troca não encontrada']);
        exit;
    }
    if ((int)$trade['created_by_team_id'] !== (int)$teamId) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Sem permissão para editar']);
        exit;
    }

    // RISE e ROOKIE não têm swap: não deixar combinar por escrito na observação
    $editLeague = $trade['league'] ?? ($user['league'] ?? null);
    if (!leagueAllowsSwap($editLeague) && noteMentionsSwap($notes)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => swapNotAllowedNoteMessage($editLeague)]);
        exit;
    }

    $stmtAcc = $pdo->prepare('SELECT COUNT(*) FROM multi_trade_teams WHERE trade_id = ? AND accepted_at IS NOT NULL');
    $stmtAcc->execute([$tradeId]);
    if ((int)$stmtAcc->fetchColumn() > 0) {
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => 'Não é possível editar: um ou mais times já aceitaram a troca']);
        exit;
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM multi_trade_items WHERE trade_id = ?')->execute([$tradeId]);
        $pdo->prepare('DELETE FROM multi_trade_teams WHERE trade_id = ?')->execute([$tradeId]);
        $pdo->prepare('UPDATE multi_trades SET notes = ? WHERE id = ?')->execute([$notes, $tradeId]);

        if (!in_array((int)$teamId, $teams, true)) $teams[] = (int)$teamId;
        $stmtTeam = $pdo->prepare('INSERT INTO multi_trade_teams (trade_id, team_id) VALUES (?, ?)');
        foreach ($teams as $tid) { $stmtTeam->execute([$tradeId, $tid]); }

        $hasMultiSnap = columnExists($pdo, 'multi_trade_items', 'player_name');
        $ovrColEdit   = playerOvrColumn($pdo);
        if ($hasMultiSnap) {
            $stmtItem = $pdo->prepare('INSERT INTO multi_trade_items (trade_id, from_team_id, to_team_id, player_id, pick_id, player_name, player_position, player_age, player_ovr) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        } else {
            $stmtItem = $pdo->prepare('INSERT INTO multi_trade_items (trade_id, from_team_id, to_team_id, player_id, pick_id) VALUES (?, ?, ?, ?, ?)');
        }
        foreach ($items as $item) {
            $fromId   = (int)($item['from_team_id'] ?? 0);
            $toId     = (int)($item['to_team_id'] ?? 0);
            $playerId = !empty($item['player_id']) ? (int)$item['player_id'] : null;
            $pickId   = !empty($item['pick_id'])   ? (int)$item['pick_id']   : null;
            if (!$fromId || !$toId || (!$playerId && !$pickId)) continue;
            if ($hasMultiSnap) {
                $pName = $item['player_name'] ?? null;
                $pPos  = $item['player_position'] ?? null;
                $pAge  = isset($item['player_age']) ? (int)$item['player_age'] : null;
                $pOvr  = isset($item['player_ovr']) ? (int)$item['player_ovr'] : null;
                if ($playerId && !$pName) {
                    $stmtFP = $pdo->prepare("SELECT name, position, age, {$ovrColEdit} AS ovr FROM players WHERE id = ?");
                    $stmtFP->execute([$playerId]);
                    $fp = $stmtFP->fetch(PDO::FETCH_ASSOC) ?: [];
                    $pName = $fp['name'] ?? null;
                    $pPos  = $fp['position'] ?? null;
                    $pAge  = isset($fp['age']) ? (int)$fp['age'] : null;
                    $pOvr  = isset($fp['ovr']) ? (int)$fp['ovr'] : null;
                }
                $stmtItem->execute([$tradeId, $fromId, $toId, $playerId, $pickId, $pName, $pPos, $pAge, $pOvr]);
            } else {
                $stmtItem->execute([$tradeId, $fromId, $toId, $playerId, $pickId]);
            }
        }
        $pdo->commit();
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[trades/editar_multipla] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Erro interno do servidor.']);
    }
    exit;
}

// PUT - Responder trade múltipla
if ($method === 'PUT' && ($_GET['action'] ?? '') === 'multi_trades') {
    $data = json_decode(file_get_contents('php://input'), true);
    $tradeId = (int)($data['trade_id'] ?? 0);
    $action = $data['action'] ?? null; // accepted, rejected, cancelled

    if (!$tradeId || !$action) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Dados inválidos']);
        exit;
    }

    $stmtTrade = $pdo->prepare('SELECT * FROM multi_trades WHERE id = ?');
    $stmtTrade->execute([$tradeId]);
    $trade = $stmtTrade->fetch(PDO::FETCH_ASSOC);
    if (!$trade) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Troca múltipla não encontrada']);
        exit;
    }

    $stmtTeamCheck = $pdo->prepare('SELECT * FROM multi_trade_teams WHERE trade_id = ? AND team_id = ?');
    $stmtTeamCheck->execute([$tradeId, $teamId]);
    $teamEntry = $stmtTeamCheck->fetch(PDO::FETCH_ASSOC);
    if (!$teamEntry) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Sem permissão para responder']);
        exit;
    }

    if ($action === 'cancelled' && (int)$trade['created_by_team_id'] !== (int)$teamId) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Só quem criou pode cancelar']);
        exit;
    }

    /* TROCA QUE JÁ ACONTECEU NÃO SE RECUSA MAIS.
       Não havia checagem de status aqui: recusar ou cancelar rodava o UPDATE
       em qualquer estado. Aconteceu na NEXT em 04/09 — a múltipla #554 foi
       aceita pelos três times às 11:49, os jogadores e a pick mudaram de time,
       e às 11:52 alguém clicou em recusar numa tela que ainda estava aberta na
       versão antiga. A troca virou "cancelada" com os elencos já trocados: nada
       foi desfeito, porque cancelar só muda o status.

       Desfazer o que já foi executado é trabalho do Reverter, no admin — ele
       devolve os ativos e agora ainda pergunta se a troca conta ou não. */
    if (in_array($action, ['rejected', 'cancelled'], true)
        && ($trade['status'] ?? '') !== 'pending') {
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => ($trade['status'] ?? '') === 'accepted'
            ? 'Esta troca já foi aceita e executada — os jogadores e picks já mudaram de time. '
            . 'Pra desfazer, só um admin pelo Reverter.'
            : 'Esta troca não está mais pendente.']);
        exit;
    }

    if ($action === 'accepted' && !areTradesEnabled($pdo, $trade['league'] ?? null)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => TRADES_LOCKED_MSG]);
        exit;
    }

    try {
        $pdo->beginTransaction();

        if ($action === 'rejected' || $action === 'cancelled') {
            /* RECUSAR GRAVA 'rejected', COM O NOME DE QUEM RECUSOU.
               Os dois casos caíam em 'cancelled' aqui, e a diferença só
               sobrevivia no webhook — a liga via "Cancelada" nos dois. Quem
               cancela é sempre o criador (há uma checagem acima); quem recusa
               é qualquer um dos outros, e por isso o time vai junto.
               @see ensureMultiTradeRejectedStatus */
            $novoStatus = $action === 'rejected' ? 'rejected' : 'cancelled';
            $stmtCancel = $pdo->prepare('UPDATE multi_trades SET status = ?, rejected_by_team_id = ? WHERE id = ?');
            $stmtCancel->execute([$novoStatus, $action === 'rejected' ? $teamId : null, $tradeId]);
            $pdo->commit();
            try {
                $event = $action === 'rejected' ? 'trade_rejected' : 'trade_cancelled';
                sendMultiTradeWebhook($pdo, (int)$tradeId, $event);
            } catch (Exception $e) {
                error_log('[multi-trade-webhook] exception trade_id=' . $tradeId . ' msg=' . $e->getMessage());
            }
            echo json_encode(['success' => true, 'status' => $novoStatus]);
            exit;
        }

        if ($action === 'accepted') {
            /*
             * UMA TROCA SÓ ACONTECE UMA VEZ.
             *
             * O aceite individual já era idempotente (o WHERE accepted_at IS
             * NULL), mas o bloco que EXECUTA a troca rodava sempre que todos
             * tivessem aceitado — e "todos aceitaram" continua verdade depois
             * que a troca acabou. Então cada clique a mais no botão refazia
             * tudo: transferia os ativos de novo e somava mais um no contador
             * de cada time.
             *
             * Medido na trade #736 (RISE, três times) em 26/09/2026: três
             * execuções às 22:18:16, 22:18:23 e 22:19:40, e os três times
             * saíram com +3 no contador em vez de +1. Mover o mesmo jogador
             * pro mesmo destino três vezes não muda o elenco, o que fez o
             * defeito passar despercebido — mas o contador conta.
             *
             * FOR UPDATE porque dois cliques podem chegar juntos: sem o
             * bloqueio de linha, os dois leriam "pending" e os dois entrariam.
             */
            $stLock = $pdo->prepare('SELECT status FROM multi_trades WHERE id = ? FOR UPDATE');
            $stLock->execute([$tradeId]);
            $statusAgora = (string)($stLock->fetchColumn() ?: '');
            if ($statusAgora === 'accepted') {
                $pdo->commit();
                echo json_encode(['success' => true, 'status' => 'accepted', 'ja_aplicada' => true]);
                exit;
            }

            $stmtAccept = $pdo->prepare('UPDATE multi_trade_teams SET accepted_at = NOW() WHERE trade_id = ? AND team_id = ? AND accepted_at IS NULL');
            $stmtAccept->execute([$tradeId, $teamId]);

            $stmtCounts = $pdo->prepare('SELECT COUNT(*) AS total, SUM(CASE WHEN accepted_at IS NOT NULL THEN 1 ELSE 0 END) AS accepted FROM multi_trade_teams WHERE trade_id = ?');
            $stmtCounts->execute([$tradeId]);
            $counts = $stmtCounts->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'accepted' => 0];
            $totalTeams = (int)$counts['total'];
            $acceptedTeams = (int)$counts['accepted'];

            if ($totalTeams > 0 && $acceptedTeams === $totalTeams) {
                $stmtTeams = $pdo->prepare('SELECT team_id FROM multi_trade_teams WHERE trade_id = ?');
                $stmtTeams->execute([$tradeId]);
                $tradeTeams = array_map('intval', $stmtTeams->fetchAll(PDO::FETCH_COLUMN));

                $league = $trade['league'] ?: $user['league'];
                foreach ($tradeTeams as $tid) {
                    if (getTeamTradesUsed($pdo, (int)$tid) >= getTeamMaxTrades($pdo, (int)$tid, $league, 3)) {
                        throw new Exception('Um dos times já atingiu o limite de trades.');
                    }
                }
                $stmtItems = $pdo->prepare('SELECT * FROM multi_trade_items WHERE trade_id = ?');
                $stmtItems->execute([$tradeId]);
                $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

                $hasMultiPickSwapCols = columnExists($pdo, 'multi_trade_items', 'pick_swap_role') && columnExists($pdo, 'multi_trade_items', 'pick_swap_pair_id');

                $stmtUpdateMultiPick = $pdo->prepare('UPDATE multi_trade_items SET pick_id = ? WHERE id = ?');
                $stmtUpdateMultiPickPair = $hasMultiPickSwapCols ? $pdo->prepare('UPDATE multi_trade_items SET pick_swap_pair_id = ? WHERE id = ?') : null;
                foreach ($items as &$item) {
                    if (!empty($item['pick_id'])) {
                        $normalizedId = normalizePickId($pdo, (int)$item['pick_id']);
                        if ($normalizedId !== (int)$item['pick_id']) {
                            $stmtUpdateMultiPick->execute([$normalizedId, $item['id']]);
                            $item['pick_id'] = $normalizedId;
                        }
                    }
                    if ($hasMultiPickSwapCols && !empty($item['pick_swap_pair_id'])) {
                        $normalizedPair = normalizePickId($pdo, (int)$item['pick_swap_pair_id']);
                        if ($normalizedPair !== (int)$item['pick_swap_pair_id']) {
                            $stmtUpdateMultiPickPair->execute([$normalizedPair, $item['id']]);
                            $item['pick_swap_pair_id'] = $normalizedPair;
                        }
                    }
                }
                unset($item);

                /* ── Yan Rule / Stepien, CONFERIDA DE NOVO NO ACEITE ──────
                   A troca de dois times já fazia isso, e pelo mesmo motivo: a
                   múltipla fica pendente enquanto os outros respondem, e nesse
                   meio-tempo as picks de qualquer um dos participantes podem
                   ter mudado de dono noutra troca. O que era legal na hora de
                   propor pode não ser mais agora, e é AGORA que executa.
                   @see backend/stepien.php */
                require_once dirname(__DIR__) . '/backend/stepien.php';
                if (stepienLigaUsa($league)) {
                    $saemAceite = $entramAceite = [];
                    foreach ($items as $it) {
                        if (empty($it['pick_id'])) continue;
                        $saemAceite[(int)$it['from_team_id']][] = (int)$it['pick_id'];
                        $entramAceite[(int)$it['to_team_id']][] = (int)$it['pick_id'];
                    }
                    $phN = implode(',', array_fill(0, count($tradeTeams), '?'));
                    $stN = $pdo->prepare("SELECT id, TRIM(CONCAT(COALESCE(city,''),' ',name)) AS nome
                                            FROM teams WHERE id IN ({$phN})");
                    $stN->execute($tradeTeams);
                    $nomesAceite = [];
                    foreach ($stN->fetchAll(PDO::FETCH_ASSOC) as $r) $nomesAceite[(int)$r['id']] = $r['nome'];

                    foreach ($tradeTeams as $tid) {
                        $tid = (int)$tid;
                        $erroSt = stepienConferir($pdo, $league, $tid,
                            $saemAceite[$tid] ?? [], $entramAceite[$tid] ?? [],
                            $nomesAceite[$tid] ?? 'Um dos times');
                        if ($erroSt !== null) throw new Exception($erroSt);
                    }
                }
                $stmtTransferPlayer = $pdo->prepare(// Quem MUDA de time chega no BANCO, nunca titular. O role vinha junto do
        // time antigo: quem era titular lá desembarcava titular aqui, e o time
        // ficava com 6 no quinteto sem ninguém ter pedido. Banco é o único
        // destino seguro — quem quiser promove depois, e a promoção já valida
        // o limite de 5.
        "UPDATE players SET team_id = ?, was_traded = 1, role = 'Banco' WHERE id = ?");
                $stmtTransferPick = $pdo->prepare('UPDATE picks SET team_id = ?, last_owner_team_id = ?, auto_generated = 0 WHERE id = ?');
                $stmtTransferCurrentDraftPick = $pdo->prepare('UPDATE picks SET team_id = ? WHERE id = ?');
                $stmtPlayerOwner = $pdo->prepare('SELECT team_id FROM players WHERE id = ?');
                $stmtPickOwner = $pdo->prepare('SELECT team_id FROM picks WHERE id = ?');

                foreach ($items as $item) {
                    if ($item['player_id']) {
                        $stmtPlayerOwner->execute([(int)$item['player_id']]);
                        $currentOwner = (int)($stmtPlayerOwner->fetchColumn() ?: 0);
                        if ($currentOwner && $currentOwner !== (int)$item['from_team_id']) {
                            if ($currentOwner !== (int)$item['to_team_id']) {
                                throw new Exception('Jogador ID ' . $item['player_id'] . ' não pertence ao time de origem.');
                            }
                        } else {
                            $stmtTransferPlayer->execute([(int)$item['to_team_id'], (int)$item['player_id']]);
                        }
                    }
                    if ($item['pick_id']) {
                        $stmtPickOwner->execute([(int)$item['pick_id']]);
                        $currentOwner = (int)($stmtPickOwner->fetchColumn() ?: 0);
                        if ($currentOwner && $currentOwner !== (int)$item['from_team_id']) {
                            if ($currentOwner !== (int)$item['to_team_id']) {
                                throw new Exception('Pick ID ' . $item['pick_id'] . ' não pertence ao time de origem.');
                            }
                        } else {
                            if (isPickCurrentDraft($pdo, (int)$item['pick_id'], $league)) {
                                // Escolha do draft atual: apenas transfere o dono
                                $stmtTransferCurrentDraftPick->execute([(int)$item['to_team_id'], (int)$item['pick_id']]);
                                syncDraftOrderPickOwner($pdo, (int)$item['pick_id'], (int)$item['from_team_id'], (int)$item['to_team_id'], $league);
                            } else {
                                $stmtTransferPick->execute([(int)$item['to_team_id'], (int)$item['from_team_id'], (int)$item['pick_id']]);
                                syncDraftOrderPickOwner($pdo, (int)$item['pick_id'], (int)$item['from_team_id'], (int)$item['to_team_id'], $league);
                            }

                            // A proteção combinada passa a viver na pick, igual
                            // ao aceite de dois times. Sem isto o draft nunca
                            // ficaria sabendo que a pick era protegida.
                            $protItem = $item['pick_protection'] ?? null;
                            if (protecaoValida($protItem) && protecaoLigaUsa($league)) {
                                $pdo->prepare('UPDATE picks SET protection = ? WHERE id = ?')
                                    ->execute([$protItem, (int)$item['pick_id']]);
                            }
                        }
                    }
                }

                if ($hasMultiPickSwapCols && !empty($items)) {
                    $swapMap = [];
                    foreach ($items as $item) {
                        if (empty($item['pick_id']) || empty($item['pick_swap_pair_id'])) {
                            continue;
                        }
                        // Escolhas do draft atual não participam de swap
                        if (isPickCurrentDraft($pdo, (int)$item['pick_id'], $league)) {
                            continue;
                        }
                        $role = strtoupper(trim((string)($item['pick_swap_role'] ?? '')));
                        if (!in_array($role, ['SB','SW'], true)) {
                            continue;
                        }
                        $swapMap[(int)$item['pick_id']] = [
                            'pair_id' => (int)$item['pick_swap_pair_id'],
                            'role' => $role
                        ];
                    }

                    if (!empty($swapMap)) {
                        $updateSwap = $pdo->prepare('UPDATE picks SET swap_type = ?, swap_pair_pick_id = ?, swap_locked = 1 WHERE id = ?');
                        $checkSwap = $pdo->prepare('SELECT swap_locked, swap_type FROM picks WHERE id = ?');
                        $processed = [];

                        foreach ($swapMap as $pickId => $info) {
                            $pairId = (int)$info['pair_id'];
                            if ($pickId === $pairId || isset($processed[$pickId])) {
                                continue;
                            }
                            if (empty($swapMap[$pairId])) {
                                throw new Exception('Swap incompleto: pares não encontrados.');
                            }
                            $roleA = $info['role'];
                            $roleB = $swapMap[$pairId]['role'];
                            if ($roleA === $roleB) {
                                throw new Exception('Swap inválido: SB e SW precisam ser diferentes.');
                            }

                            foreach ([$pickId, $pairId] as $pid) {
                                $checkSwap->execute([(int)$pid]);
                                $row = $checkSwap->fetch(PDO::FETCH_ASSOC) ?: [];
                                if (!empty($row['swap_locked']) || !empty($row['swap_type'])) {
                                    throw new Exception('Swap inválido: pick já está travada para swap.');
                                }
                            }

                            $updateSwap->execute([$roleA, $pairId, $pickId]);
                            $updateSwap->execute([$roleB, $pickId, $pairId]);
                            $processed[$pickId] = true;
                            $processed[$pairId] = true;
                        }

                        // Se a ordem do draft já existe, o swap combinado agora
                        // precisa valer nela também — mesma lógica da troca de 2 times.
                        try {
                            $ds = findActiveDraftSession($pdo, $league, null, null);
                            if ($ds) draftSincronizarOrdem($pdo, (int)$ds['id']);
                        } catch (Throwable $e) {
                            error_log('[multi-trades/swap_na_ordem] ' . $e->getMessage());
                        }
                    }
                }

                foreach ($tradeTeams as $tid) {
                    syncTeamTradeCounter($pdo, (int)$tid);
                }
                $stmtIncTrades = $pdo->prepare('UPDATE teams SET trades_used = trades_used + 1 WHERE id = ?');
                foreach ($tradeTeams as $tid) {
                    $stmtIncTrades->execute([(int)$tid]);
                }

                $pdo->prepare('UPDATE multi_trades SET status = ? WHERE id = ?')->execute(['accepted', $tradeId]);

                /*
                 * O ANÚNCIO ENTRA NA MESMA TRANSAÇÃO DA TROCA.
                 *
                 * Já esteve logo depois do commit, o que não bastou: em
                 * 27/09/2026, 12:49:58, a quádrupla #691 executou inteira — os
                 * sete ativos e os quatro contadores estão no superlog — e o
                 * anúncio não saiu nem deixou erro. Entre o commit e ele havia
                 * uma chamada a mais; o script morreu ali, e um script que
                 * morre depois do commit deixa a troca feita e o grupo sem
                 * saber. Não dá pra confiar em nada que aconteça depois.
                 *
                 * Dentro da transação são os dois ou nenhum: a troca que o app
                 * aplicou é a troca que o The Pathetic viu. É só um INSERT na
                 * fila — a entrega quem faz é o worker, depois.
                 */
                try {
                    $an = anunciarMultiTradeNoGrupo($pdo, (int)$tradeId);
                    if (!$an['anunciou']) error_log("[anuncio-trade] #{$tradeId} nao anunciada: {$an['motivo']}");
                } catch (\Throwable $e) {
                    // Anúncio não derruba troca: o negócio vale mesmo sem aviso.
                    error_log('[anuncio-trade] trade_id=' . $tradeId . ' msg=' . $e->getMessage());
                }

                $pdo->commit();
                rascunhosLimparFurados($pdo);   // os ativos trocaram de time

                // O anúncio já foi enfileirado junto com a troca, lá em cima.
                // Aqui só se empurra a fila, que é HTTP e pode morrer à vontade.
                try { whatsappEsvaziarUmaVez($pdo); }
                catch (\Throwable $e) { error_log('[anuncio-trade] fila: ' . $e->getMessage()); }

                try {
                    sendMultiTradeWebhook($pdo, (int)$tradeId, 'trade_accepted');
                } catch (\Throwable $e) {
                    error_log('[multi-trade-webhook] trade_id=' . $tradeId . ' msg=' . $e->getMessage());
                }
                echo json_encode(['success' => true, 'status' => 'accepted']);
                exit;
            }

            $pdo->commit();
            echo json_encode([
                'success' => true,
                'status' => 'pending',
                'teams_total' => $totalTeams,
                'teams_accepted' => $acceptedTeams
            ]);
            exit;
        }

        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Ação inválida']);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[multi-trade] aceite: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Erro ao processar troca múltipla']);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[multi-trade] aceite: ' . $e->getMessage());
        /* A MENSAGEM DA REGRA VAI PRA TELA. As Exception lançadas aqui dentro
           são todas texto escrito pra quem está do outro lado — limite de
           trocas, pick que já não é do dono, Yan Rule. Trocar isso por "Erro
           ao processar troca múltipla" fazia o GM levar um erro mudo e ter
           que perguntar no grupo. Falha de banco continua genérica: ela cai
           no catch de PDOException logo acima. */
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// PUT - Responder trade (aceitar/rejeitar/cancelar)
if ($method === 'PUT') {
    $data = json_decode(file_get_contents('php://input'), true);
    
    $tradeId = $data['trade_id'] ?? null;
    $action = $data['action'] ?? null; // accepted, rejected, cancelled
    $responseNotes = $data['response_notes'] ?? '';
    
    if (!$tradeId || !$action) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Dados inválidos']);
        exit;
    }
    
    // Verificar se o usuário pode responder esta trade
    $stmtCheck = $pdo->prepare('SELECT * FROM trades WHERE id = ? AND (from_team_id = ? OR to_team_id = ?)');
    $stmtCheck->execute([$tradeId, $teamId, $teamId]);
    $trade = $stmtCheck->fetch();
    
    if (!$trade) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Trade não encontrada ou sem permissão']);
        exit;
    }

    // RISE e ROOKIE não têm swap: não deixar combinar por escrito na resposta
    $respLeague = $trade['league'] ?: ($user['league'] ?? null);
    if (!leagueAllowsSwap($respLeague) && noteMentionsSwap($responseNotes)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => swapNotAllowedNoteMessage($respLeague)]);
        exit;
    }

    // Verificar se pode cancelar (só quem enviou)
    if ($action === 'cancelled' && $trade['from_team_id'] != $teamId) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Só quem enviou pode cancelar']);
        exit;
    }
    
    // Verificar se pode aceitar/rejeitar (só quem recebeu)
    if (($action === 'accepted' || $action === 'rejected') && $trade['to_team_id'] != $teamId) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Só quem recebeu pode aceitar/rejeitar']);
        exit;
    }

    $currentStatus = (string)($trade['status'] ?? '');
    if ($currentStatus !== 'pending') {
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => 'Trade ja foi processada. Atualize a pagina.']);
        exit;
    }
    
    if ($action === 'accepted') {
        $tradeLeague = $trade['league'] ?? null;
        if (!$tradeLeague) {
            $tradeLeague = getTeamLeague($pdo, (int)$trade['from_team_id'])
                ?? getTeamLeague($pdo, (int)$trade['to_team_id'])
                ?? $user['league'];
        }
        if (!areTradesEnabled($pdo, $tradeLeague)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => TRADES_LOCKED_MSG]);
            exit;
        }
        // Vale também na hora de aceitar: a proposta pode ter sido enviada antes
        // do draft fechar, e executar com elenco velho desequilibra a troca.
        $bloqueioAceite = bloqueioPorElencoDesatualizado(
            $pdo, [$trade['from_team_id'], $trade['to_team_id']], $tradeLeague
        );
        if ($bloqueioAceite !== null) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $bloqueioAceite]);
            exit;
        }
        /* PICK JÁ ESCOLHIDA NÃO SE TROCA MAIS.
           A limpeza da listagem cancela essas propostas, mas ela roda quando
           alguém abre a tela — entre o draft consumir a pick e isso acontecer,
           o aceite continuava passando. Aqui é o ponto que decide de verdade:
           barra e cancela a proposta, pra ela não voltar a aparecer pendente. */
        $picksGastas = picksUsadasDaTroca($pdo, (int)$tradeId);
        if ($picksGastas) {
            $pdo->prepare("UPDATE trades SET status = 'cancelled' WHERE id = ? AND status = 'pending'")
                ->execute([(int)$tradeId]);
            http_response_code(400);
            echo json_encode(['success' => false, 'error' =>
                'Esta troca foi cancelada: ' . implode(', ', $picksGastas)
                . (count($picksGastas) === 1 ? ' já foi usada' : ' já foram usadas')
                . ' no draft.']);
            exit;
        }

        // O limite é por time, não por liga: a punição pode ter cortado
        // trocas de um dos dois (ver getTeamMaxTrades).
        $ligaDaTroca = $tradeLeague ?: $user['league'];

        /* Yan Rule / Stepien conferida DE NOVO no aceite, e não só ao propor.
           Entre uma coisa e outra o quadro muda: o time pode ter fechado
           outra troca, ou ter perdido uma pick por punição. Uma proposta
           legal na terça vira ilegal na quinta, e é o aceite que faz valer. */
        require_once dirname(__DIR__) . '/backend/stepien.php';
        if (stepienLigaUsa($ligaDaTroca)) {
            /* `from_team` é um SIM/NÃO, não um id: 1 = o item sai de quem
               propôs, 0 = sai de quem recebeu a proposta. */
            $stPk = $pdo->prepare("SELECT pick_id, from_team FROM trade_items
                                    WHERE trade_id = ? AND pick_id IS NOT NULL");
            $stPk->execute([(int)$tradeId]);
            $de   = (int)$trade['from_team_id'];
            $para = (int)$trade['to_team_id'];
            $saemDe = $saemPara = [];
            foreach ($stPk->fetchAll(PDO::FETCH_ASSOC) as $it) {
                if ((int)$it['from_team'] === 1) $saemDe[]   = (int)$it['pick_id'];
                else                             $saemPara[] = (int)$it['pick_id'];
            }
            foreach ([[$de, $saemDe, $saemPara], [$para, $saemPara, $saemDe]] as [$tid, $saem, $entram]) {
                $erroStepien = stepienConferir($pdo, $ligaDaTroca, $tid, $saem, $entram, 'O time');
                if ($erroStepien !== null) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => $erroStepien]);
                    exit;
                }
            }
        }

        $fromTradesUsed = getTeamTradesUsed($pdo, (int)$trade['from_team_id']);
        if ($fromTradesUsed >= getTeamMaxTrades($pdo, (int)$trade['from_team_id'], $ligaDaTroca, 3)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'O time proponente já atingiu o limite de trades para esta temporada.']);
            exit;
        }
        $maxTrades = getTeamMaxTrades($pdo, (int)$trade['to_team_id'], $ligaDaTroca, 3);
        $toTradesUsed = getTeamTradesUsed($pdo, (int)$trade['to_team_id']);
        if ($toTradesUsed >= $maxTrades) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Seu time já atingiu o limite de trades para esta temporada.']);
            exit;
        }
        // Preenche ciclo da trade, se existir a coluna, com o ciclo do time receptor no momento da aceitação
        try {
            $hasCycleCol = (bool)$pdo->query("SHOW COLUMNS FROM trades LIKE 'cycle'")->fetch();
            if ($hasCycleCol) {
                $stmtCycle = $pdo->prepare('SELECT current_cycle FROM teams WHERE id = ?');
                $stmtCycle->execute([$trade['to_team_id']]);
                $cycle = (int)($stmtCycle->fetchColumn() ?: 0);
                if ($cycle > 0) {
                    $pdo->prepare('UPDATE trades SET cycle = ? WHERE id = ?')->execute([$cycle, $tradeId]);
                }
            }
        } catch (Exception $e) {}
    }

    try {
        $pdo->beginTransaction();
        
        // Atualizar status e observação de resposta
        $stmtUpdate = $pdo->prepare('UPDATE trades SET status = ?, response_notes = ? WHERE id = ?');
        $stmtUpdate->execute([$action, $responseNotes, $tradeId]);
        
    // Se aceito, executar a trade (transferir jogadores e picks)
        if ($action === 'accepted') {
            // Buscar itens da trade
            $stmtItems = $pdo->prepare('SELECT * FROM trade_items WHERE trade_id = ?');
            $stmtItems->execute([$tradeId]);
            $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

            $hasSnapshot = columnExists($pdo, 'trade_items', 'player_name');
            $hasPickSwapCols = columnExists($pdo, 'trade_items', 'pick_swap_role') && columnExists($pdo, 'trade_items', 'pick_swap_pair_id');
            $ovrCol = playerOvrColumn($pdo);
            if ($hasSnapshot && !empty($items)) {
                $stmtSnapshot = $pdo->prepare(
                    "UPDATE trade_items
                     SET player_name = ?, player_position = ?, player_age = ?, player_ovr = ?
                     WHERE id = ?"
                );
                $stmtFetchPlayer = $pdo->prepare("SELECT name, position, age, {$ovrCol} AS ovr FROM players WHERE id = ?");

                foreach ($items as $item) {
                    if (empty($item['player_id'])) {
                        continue;
                    }
                    if (!empty($item['player_name'])) {
                        continue;
                    }
                    $stmtFetchPlayer->execute([(int)$item['player_id']]);
                    $p = $stmtFetchPlayer->fetch(PDO::FETCH_ASSOC) ?: [];
                    $stmtSnapshot->execute([
                        $p['name'] ?? null,
                        $p['position'] ?? null,
                        isset($p['age']) ? (int)$p['age'] : null,
                        isset($p['ovr']) ? (int)$p['ovr'] : null,
                        (int)$item['id']
                    ]);
                }
            }

            $stmtUpdateTradeItemPick = $pdo->prepare('UPDATE trade_items SET pick_id = ? WHERE id = ?');
            $stmtUpdateTradeItemPair = $hasPickSwapCols ? $pdo->prepare('UPDATE trade_items SET pick_swap_pair_id = ? WHERE id = ?') : null;

            foreach ($items as &$item) {
                if (!empty($item['pick_id'])) {
                    $normalizedId = normalizePickId($pdo, (int)$item['pick_id']);
                    if ($normalizedId !== (int)$item['pick_id']) {
                        $stmtUpdateTradeItemPick->execute([$normalizedId, $item['id']]);
                        $item['pick_id'] = $normalizedId;
                    }
                }
                if ($hasPickSwapCols && !empty($item['pick_swap_pair_id'])) {
                    $normalizedPair = normalizePickId($pdo, (int)$item['pick_swap_pair_id']);
                    if ($normalizedPair !== (int)$item['pick_swap_pair_id']) {
                        $stmtUpdateTradeItemPair->execute([$normalizedPair, $item['id']]);
                        $item['pick_swap_pair_id'] = $normalizedPair;
                    }
                }
            }
            unset($item);
            
            $stmtTransferPlayer = $pdo->prepare(// Mesma regra da troca simples: chega no banco. Ver o comentário lá.
            "UPDATE players SET team_id = ?, was_traded = 1, role = 'Banco' WHERE id = ? AND team_id = ?");
            $stmtTransferPick = $pdo->prepare('UPDATE picks SET team_id = ?, last_owner_team_id = ?, auto_generated = 0 WHERE id = ? AND team_id = ?');
            $stmtTransferCurrentDraftPick = $pdo->prepare('UPDATE picks SET team_id = ? WHERE id = ? AND team_id = ?');

            foreach ($items as $item) {
                if ($item['player_id']) {
                    // Transferir jogador
                    $expectedOwner = $item['from_team'] ? $trade['from_team_id'] : $trade['to_team_id'];
                    $newTeamId = $item['from_team'] ? $trade['to_team_id'] : $trade['from_team_id'];
                    $stmtTransferPlayer->execute([$newTeamId, $item['player_id'], $expectedOwner]);
                    if ($stmtTransferPlayer->rowCount() === 0) {
                        throw new Exception('Jogador ID ' . $item['player_id'] . ' não está mais disponível para transferência');
                    }
                }

                if ($item['pick_id']) {
                    // Transferir pick
                    $expectedOwner = $item['from_team'] ? $trade['from_team_id'] : $trade['to_team_id'];
                    $newTeamId = $item['from_team'] ? $trade['to_team_id'] : $trade['from_team_id'];
                    if (isPickCurrentDraft($pdo, (int)$item['pick_id'], $tradeLeague)) {
                        // Escolha do draft atual: apenas transfere o dono, sem alterar outros campos
                        $stmtTransferCurrentDraftPick->execute([$newTeamId, $item['pick_id'], $expectedOwner]);
                        if ($stmtTransferCurrentDraftPick->rowCount() === 0) {
                            throw new Exception('Pick ID ' . $item['pick_id'] . ' não está mais disponível para transferência');
                        }
                        syncDraftOrderPickOwner($pdo, (int)$item['pick_id'], (int)$expectedOwner, (int)$newTeamId, $tradeLeague);
                    } else {
                        $stmtTransferPick->execute([$newTeamId, $expectedOwner, $item['pick_id'], $expectedOwner]);
                        if ($stmtTransferPick->rowCount() === 0) {
                            throw new Exception('Pick ID ' . $item['pick_id'] . ' não está mais disponível para transferência');
                        }
                        syncDraftOrderPickOwner($pdo, (int)$item['pick_id'], (int)$expectedOwner, (int)$newTeamId, $tradeLeague);
                    }

                    // A proteção combinada na troca passa a viver NA PICK. No
                    // item da troca ela seria só histórico: quem precisa saber
                    // que a pick é protegida é o draft, meses depois, e a
                    // trava do ano seguinte, o tempo todo.
                    $protItem = $item['pick_protection'] ?? null;
                    if (protecaoValida($protItem) && protecaoLigaUsa($tradeLeague)) {
                        $pdo->prepare('UPDATE picks SET protection = ? WHERE id = ?')
                            ->execute([$protItem, (int)$item['pick_id']]);
                    }
                }
            }

            if ($hasPickSwapCols && !empty($items)) {
                $swapMap = [];
                foreach ($items as $item) {
                    if (empty($item['pick_id']) || empty($item['pick_swap_pair_id'])) {
                        continue;
                    }
                    // Escolhas do draft atual não participam de swap
                    if (isPickCurrentDraft($pdo, (int)$item['pick_id'], $tradeLeague)) {
                        continue;
                    }
                    $role = strtoupper(trim((string)($item['pick_swap_role'] ?? '')));
                    if (!in_array($role, ['SB','SW'], true)) {
                        continue;
                    }
                    $swapMap[(int)$item['pick_id']] = [
                        'pair_id' => (int)$item['pick_swap_pair_id'],
                        'role' => $role
                    ];
                }

                if (!empty($swapMap)) {
                    $updateSwap = $pdo->prepare('UPDATE picks SET swap_type = ?, swap_pair_pick_id = ?, swap_locked = 1 WHERE id = ?');
                    $checkSwap = $pdo->prepare('SELECT swap_locked, swap_type FROM picks WHERE id = ?');
                    $processed = [];

                    foreach ($swapMap as $pickId => $info) {
                        $pairId = (int)$info['pair_id'];
                        if ($pickId === $pairId || isset($processed[$pickId])) {
                            continue;
                        }
                        if (empty($swapMap[$pairId])) {
                            throw new Exception('Swap incompleto: pares não encontrados.');
                        }
                        $roleA = $info['role'];
                        $roleB = $swapMap[$pairId]['role'];
                        if ($roleA === $roleB) {
                            throw new Exception('Swap inválido: SB e SW precisam ser diferentes.');
                        }

                        foreach ([$pickId, $pairId] as $pid) {
                            $checkSwap->execute([(int)$pid]);
                            $row = $checkSwap->fetch(PDO::FETCH_ASSOC) ?: [];
                            if (!empty($row['swap_locked']) || !empty($row['swap_type'])) {
                                throw new Exception('Swap inválido: pick já está travada para swap.');
                            }
                        }

                        $updateSwap->execute([$roleA, $pairId, $pickId]);
                        $updateSwap->execute([$roleB, $pickId, $pairId]);
                        $processed[$pickId] = true;
                        $processed[$pairId] = true;
                    }

                    // Se a ordem do draft já existe, o swap combinado agora
                    // precisa valer nela também — senão só passaria a valer na
                    // próxima vez que alguém regerasse a ordem.
                    try {
                        $ds = findActiveDraftSession($pdo, $tradeLeague, null, null);
                        if ($ds) draftSincronizarOrdem($pdo, (int)$ds['id']);
                    } catch (Throwable $e) {
                        error_log('[trades/swap_na_ordem] ' . $e->getMessage());
                    }
                }
            }

            // Atualizar contador de trades por time
            syncTeamTradeCounter($pdo, (int)$trade['from_team_id']);
            syncTeamTradeCounter($pdo, (int)$trade['to_team_id']);
            $stmtIncTrades = $pdo->prepare('UPDATE teams SET trades_used = trades_used + 1 WHERE id = ?');
            $stmtIncTrades->execute([(int)$trade['from_team_id']]);
            if ((int)$trade['to_team_id'] !== (int)$trade['from_team_id']) {
                $stmtIncTrades->execute([(int)$trade['to_team_id']]);
            }

            /* A ORDEM DO DRAFT ACOMPANHA QUALQUER TROCA DE PICK.
               Isto rodava só quando a troca tinha swap. Uma troca simples —
               te dou a escolha 2, me dá a 3 — mudava o dono na tabela de
               picks e deixava a ordem do draft como estava: a pick aparecia
               trocada no perfil do time e com o nome antigo no quadro do
               draft, até alguém reaplicar a ordem.

               Aqui, no fim de tudo, os donos já são os definitivos. */
            try {
                $ligaDaTroca = $tradeLeague ?? null;
                if ($ligaDaTroca) {
                    $dsOrdem = findActiveDraftSession($pdo, $ligaDaTroca, null, null);
                    if ($dsOrdem) draftSincronizarOrdem($pdo, (int)$dsOrdem['id']);
                }
            } catch (Throwable $e) {
                error_log('[trades/ordem_apos_troca] ' . $e->getMessage());
            }
        }

        $pdo->commit();
        // Trade aceita move jogador e pick: todo rascunho que contava com eles
        // morre agora, sem esperar alguém abrir a tela de trocas.
        if ($action === 'accepted') rascunhosLimparFurados($pdo);
        try {
            $event = $action === 'accepted' ? 'trade_accepted' : ($action === 'rejected' ? 'trade_rejected' : 'trade_cancelled');
            sendTradeWebhook($pdo, (int)$tradeId, $event);
        } catch (Exception $e) {
            error_log('[trade-webhook] exception trade_id=' . $tradeId . ' msg=' . $e->getMessage());
        }
        sendTradePush($pdo, (int)$tradeId, $action === 'accepted' ? 'trade_accepted' : ($action === 'rejected' ? 'trade_rejected' : 'trade_cancelled'));
        echo json_encode(['success' => true]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[trade_accept] ' . $e->getMessage());
        if (str_contains($e->getMessage(), 'uniq_pick')) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Uma das picks já foi negociada e não pode ser transferida novamente. Atualize a proposta.']);
        } else {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Erro ao processar trade']);
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        error_log('[trade_accept] ' . $e->getMessage());
        echo json_encode(['success' => false, 'error' => 'Erro ao processar trade']);
    }
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Método não permitido']);
