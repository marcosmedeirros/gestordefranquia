<?php
/**
 * Recebe as mensagens do grupo pela Evolution e responde aos comandos.
 *
 * Por que aqui e não na máquina local: a Evolution consegue fazer chamada de
 * SAÍDA, mesmo estando num PC doméstico. Então ela mesma avisa a Hostinger
 * quando chega mensagem — sem túnel, sem porta aberta, sem IP fixo.
 *
 * E a resposta não precisa de canal novo: ela entra na whatsapp_fila e o worker
 * que já roda (bot/whatsapp-local.php) entrega. Um endpoint, nada mais.
 *
 * A janela de 08:45–18:00 NÃO vale para comando: quem perguntou está esperando
 * resposta, e responder não é notificação não solicitada. Ver o tipo 'comando'
 * em whatsappProcessarFila().
 *
 * Configurar na Evolution (uma vez):
 *   POST /webhook/set/fba
 *   { "webhook": { "enabled": true,
 *                  "url": "https://fbabrasil.com.br/api/whatsapp-webhook.php",
 *                  "headers": { "x-fba-token": "<bot_token>" },
 *                  "events": ["MESSAGES_UPSERT"] } }
 */
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/whatsapp.php';
require_once __DIR__ . '/whatsapp-comandos.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = db();
ensureWhatsAppTables($pdo);

// ── Autenticação: mesmo token do worker ─────────────────────────────────
// Preferência pelo header: token na query fica gravado no banco da Evolution e
// em qualquer log de acesso pelo caminho. Aceito na URL só como alternativa,
// pra não depender de o webhook da Evolution suportar headers.
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$enviado = stripos($auth, 'Bearer ') === 0
    ? trim(substr($auth, 7))
    : (string)($_SERVER['HTTP_X_FBA_TOKEN'] ?? $_GET['token'] ?? '');
$esperado = (string)($pdo->query("SELECT bot_token FROM whatsapp_config WHERE id = 1")->fetchColumn() ?: '');
if ($esperado === '' || $enviado === '' || !hash_equals($esperado, $enviado)) {
    http_response_code(401);
    echo json_encode(['erro' => 'Token inválido']);
    exit;
}

$bruto = file_get_contents('php://input');
$evento = json_decode($bruto, true);
if (!is_array($evento)) {
    // Sempre 200 pra Evolution: erro daqui não pode fazer ela ficar
    // reenviando o mesmo evento em looping.
    echo json_encode(['ok' => true, 'ignorado' => 'payload nao-json']);
    exit;
}

/* RESPONDE PRA EVOLUTION ANTES DE PENSAR.
   Um /duvida que consulta memória, time e apelido leva 40–55 s no modelo
   (medido em 11/09/2026). A Evolution não espera isso: desiste do webhook, o
   servidor derruba o PHP no meio, e a mensagem — já marcada como vista —
   nunca é respondida, nem no reenvio. Era o "de vez em quando ele não
   funciona". Agora a Evolution recebe o OK na hora e o resto roda solto;
   a resposta sai pela fila, como sempre saiu. */
ignore_user_abort(true);
set_time_limit(300);
echo json_encode(['ok' => true, 'recebido' => true]);
if (function_exists('litespeed_finish_request')) {
    litespeed_finish_request();
} elseif (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    @ob_flush();
    flush();
}

/**
 * Texto da mensagem, seja qual for o formato que a Evolution mandar.
 * Mensagem simples vem em conversation; com citação ou formatação, em
 * extendedTextMessage.
 */
function wcTextoDaMensagem(array $msg): string
{
    foreach ([
        $msg['conversation'] ?? null,
        $msg['extendedTextMessage']['text'] ?? null,
        $msg['imageMessage']['caption'] ?? null,
        $msg['videoMessage']['caption'] ?? null,
    ] as $t) {
        if (is_string($t) && trim($t) !== '') return trim($t);
    }
    return '';
}

/**
 * Quem mandou a mensagem, com o número de telefone quando ele existir.
 *
 * Em grupo o remoteJid é o grupo e a pessoa vem no participant. O problema é
 * que o WhatsApp migrou para LID: em vez de 5511999999999@s.whatsapp.net, o
 * participant passa a vir como 123456789012345@lid, um identificador interno
 * que NÃO é o telefone. Quem lê só o participant acha que tem o número, faz a
 * busca no cadastro e não encontra ninguém — que foi exatamente o que
 * aconteceu com o /meuelenco.
 *
 * O número de verdade, quando o LID está em uso, vem num campo paralelo. O
 * nome dele mudou entre versões do Baileys e da Evolution, então tento todos
 * os conhecidos e fico com o primeiro que for um JID de telefone.
 *
 * Devolve o JID escolhido, ou o LID se não houver telefone nenhum — melhor um
 * identificador estável do que string vazia, porque o voto do quiz precisa
 * distinguir uma pessoa da outra mesmo sem saber quem é.
 */
function wcRemetenteDaMensagem(array $m): string
{
    $candidatos = [
        $m['key']['participantPn']  ?? null,
        $m['key']['participantAlt'] ?? null,
        $m['key']['senderPn']       ?? null,
        $m['participantPn']         ?? null,
        $m['participantAlt']        ?? null,
        $m['key']['participant']    ?? null,
        $m['participant']           ?? null,
    ];

    $reserva = '';
    foreach ($candidatos as $c) {
        $c = trim((string)$c);
        if ($c === '') continue;
        // @s.whatsapp.net é telefone; @lid é o id interno.
        if (str_contains($c, '@s.whatsapp.net') || !str_contains($c, '@')) return $c;
        if ($reserva === '') $reserva = $c;
    }
    return $reserva;
}

/* ══════════════════════════════════════════════════════════════════════════
   FALAR COM O BOT SEM DIGITAR COMANDO.

   Até aqui o bot só existia depois de uma barra. Isso o deixava com cara de
   máquina de consulta: ninguém "conversa" digitando /duvida, e a pergunta
   seguinte — "e o segundo?" — não chegava nele.

   Agora ele também atende quando o MARCAM e quando RESPONDEM uma mensagem
   dele. As duas coisas são o jeito natural de chamar alguém num grupo.
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * O número do próprio bot, aprendido sozinho e guardado.
 *
 * Não existe em configuração nenhuma, e pedir pro admin digitar seria mais um
 * campo pra ficar errado depois de uma troca de número. Mas ele passa por aqui
 * o tempo todo: `sender` no topo do evento, e o `participant` de qualquer
 * mensagem que o próprio bot mandou (fromMe). Aprende na primeira e guarda.
 */
function wcNumeroDoBot(PDO $pdo, array $evento, array $mensagens): array
{
    static $cache = null;
    if ($cache !== null) return $cache;

    try {
        foreach (['numero_bot', 'lid_bot'] as $col) {
            if (!$pdo->query("SHOW COLUMNS FROM whatsapp_config LIKE '{$col}'")->fetch()) {
                $pdo->exec("ALTER TABLE whatsapp_config ADD COLUMN {$col} VARCHAR(40) NULL");
            }
        }
        $g = $pdo->query("SELECT numero_bot, lid_bot FROM whatsapp_config WHERE id = 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $g = [];
    }
    $numero = (string)($g['numero_bot'] ?? '');
    $lid    = (string)($g['lid_bot'] ?? '');

    /* O LID TAMBÉM, e não só o telefone.
       O WhatsApp migrou pra LID — um id interno que NÃO é o número — e este
       projeto já apanhou disso no /meuelenco. Numa menção, o que vai no texto
       e no mentionedJid pode ser o LID; comparar só com o telefone erra 100%
       das vezes nesse caso, e sem sintoma nenhum. */
    $achaNo = function ($v) use (&$numero, &$lid) {
        $v = (string)$v;
        $d = preg_replace('/\D+/', '', explode('@', $v)[0] ?? '');
        if (strlen($d) < 8) return;
        if (str_contains($v, '@lid'))                 { $lid = $d; return; }
        if (str_contains($v, '@s.whatsapp.net'))      { $numero = $d; return; }
        if ($numero === '') $numero = $d;
    };

    $achaNo($evento['sender'] ?? '');
    $achaNo($evento['senderLid'] ?? '');

    /* AS MENSAGENS DO PRÓPRIO BOT são a fonte do LID.
       O `sender` do evento traz o telefone; o LID só aparece no eco de uma
       mensagem que ELE mandou. O nome do campo mudou entre versões do Baileys
       e da Evolution — e como não dá pra perguntar pra Evolution daqui (a
       config dela vive na VPS, não no servidor), varro todos os candidatos e
       registro o que veio. Se nenhum servir, o log diz quais campos existiam,
       que é o que falta pra saber onde procurar. */
    foreach ($mensagens as $m) {
        if (empty($m['key']['fromMe'])) continue;
        foreach (['participantPn', 'participantAlt', 'participantLid', 'participant',
                  'senderPn', 'senderLid', 'remoteJidAlt'] as $k) {
            $achaNo($m['key'][$k] ?? '');
            $achaNo($m[$k] ?? '');
        }
        if ($lid === '') {
            error_log('[whatsapp/identidade] mensagem do bot sem LID à vista. campos em key: '
                    . implode(',', array_keys((array)($m['key'] ?? []))));
        }
    }

    if ($numero !== (string)($g['numero_bot'] ?? '') || $lid !== (string)($g['lid_bot'] ?? '')) {
        try {
            $pdo->prepare("UPDATE whatsapp_config SET numero_bot = ?, lid_bot = ? WHERE id = 1")
                ->execute([$numero ?: null, $lid ?: null]);
        } catch (Throwable $e) {
            error_log('[whatsapp] guardar identidade do bot: ' . $e->getMessage());
        }
    }
    // Os dois vão juntos: quem compara tem que aceitar qualquer um dos dois.
    return $cache = array_values(array_filter([$numero, $lid], fn($x) => $x !== ''));
}

/**
 * Todo contextInfo que a Evolution possa ter posto na mensagem.
 *
 * O campo muda de lugar conforme o tipo: texto puro com citação vai em
 * extendedTextMessage, legenda de imagem em imageMessage, e algumas versões
 * repetem no topo. Procurar num lugar só é como o primeiro teste falhou.
 */
function wcContextos(array $m): array
{
    $msg = $m['message'] ?? [];
    $ctx = [];
    foreach (['extendedTextMessage', 'imageMessage', 'videoMessage', 'documentMessage',
              'audioMessage', 'stickerMessage'] as $k) {
        if (isset($msg[$k]['contextInfo'])) $ctx[] = (array)$msg[$k]['contextInfo'];
    }
    if (isset($msg['contextInfo'])) $ctx[] = (array)$msg['contextInfo'];
    if (isset($m['contextInfo']))   $ctx[] = (array)$m['contextInfo'];
    return $ctx;
}

/**
 * APRENDE O LID DO BOT PELA MENSAGEM QUE CITARAM.
 *
 * O LID é o identificador que o WhatsApp usa hoje no lugar do telefone, e é
 * com ele que as menções chegam. O bot não tem como saber o próprio: o
 * `sender` do evento traz o telefone, e a Evolution NÃO entrega ao webhook as
 * mensagens que ele mesmo manda — medido, não suposto: nenhuma linha
 * [whatsapp/identidade] apareceu no log depois de meia hora de grupo ativo.
 *
 * Mas quando alguém RESPONDE uma mensagem, o payload traz duas coisas: quem
 * escreveu a citada (o LID dela) e o TEXTO da citada. Então dá pra provar em
 * vez de deduzir: se o texto citado é igual a um que nós enfileiramos pra
 * aquele grupo, a mensagem é nossa, e o autor dela é o bot.
 *
 * É prova e não palpite de propósito. Chutar o LID pelo horário de uma
 * mensagem faria o bot responder toda vez que alguém marcasse um GM
 * específico — e ninguém entenderia por quê.
 */
function wcAprenderLidPelaCitacao(PDO $pdo, array $m, string $grupo, array $ids): void
{
    // Já tem LID? Nada a fazer. (Dois ids = telefone + LID.)
    if (count($ids) >= 2 || $grupo === '') return;

    foreach (wcContextos($m) as $ctx) {
        $citada = $ctx['quotedMessage'] ?? null;
        if (!is_array($citada)) continue;

        $texto = wcTextoDaMensagem($citada);
        if (mb_strlen($texto) < 20) continue;   // curto demais pra identificar

        $autor = '';
        foreach (['participant', 'participantPn', 'participantAlt'] as $k) {
            $v = (string)($ctx[$k] ?? '');
            if ($v !== '') { $autor = $v; break; }
        }
        $lid = wcDigitos($autor);
        if (!str_contains($autor, '@lid') || strlen($lid) < 8) continue;

        try {
            // O começo basta, e é o que sobrevive a emoji e quebra de linha.
            $st = $pdo->prepare("SELECT COUNT(*) FROM whatsapp_fila
                                  WHERE destino = ? AND texto LIKE ?
                                    AND created_at > NOW() - INTERVAL 7 DAY");
            $st->execute([$grupo, mb_substr($texto, 0, 60) . '%']);
            if ((int)$st->fetchColumn() === 0) continue;   // não é mensagem nossa

            $pdo->prepare("UPDATE whatsapp_config SET lid_bot = ? WHERE id = 1")->execute([$lid]);
            error_log('[whatsapp/identidade] LID do bot aprendido pela citação: ' . $lid);
            return;
        } catch (Throwable $e) {
            error_log('[whatsapp/identidade] citação: ' . $e->getMessage());
        }
    }
}

/** Só os dígitos de um JID: "5511999@s.whatsapp.net" -> "5511999". */
function wcDigitos($v): string
{
    return preg_replace('/\D+/', '', explode('@', (string)$v)[0] ?? '');
}

/**
 * ── QUEM SÓ PODE USAR COMANDO EM CERTOS LUGARES ──────────────────────
 *
 * Mapa de telefone → os jids onde aquele número pode falar com o bot.
 *
 * É uma EXCEÇÃO NOMINAL, não uma lista de permissões: quem não está no
 * mapa não é afetado em nada, e continua atendido onde sempre foi. Por
 * isso o mapa vive aqui, à vista, e não numa tabela — são poucos casos,
 * cada um é uma decisão do dono da liga, e ler o arquivo é mais rápido
 * que consultar o banco pra descobrir por que alguém não é respondido.
 *
 * O bloqueio é SILENCIOSO. Responder "você não pode usar o bot aqui"
 * anunciaria a restrição ao grupo inteiro toda vez que a pessoa tentasse,
 * o que é humilhação pública por algo que é combinação entre duas pessoas.
 * O log registra a tentativa pra quem precisar conferir.
 */
const WC_SO_NESTES_LUGARES = [
    /* Kleberson Barreto Costa (22/10/2026): só nos dois chat-offs. */
    '5579998087450' => [
        '120363410921432279@g.us',   // FBA Chat off ELITE
        '120363368960030310@g.us',   // Chat-Off | Geral
    ],
];

/**
 * Este número pode usar comando NESTE lugar?
 *
 * @param string $deQuem  jid de quem falou
 * @param string $onde    jid do grupo, ou da conversa privada
 */
function wcPodeUsarComandoAqui(string $deQuem, string $onde): bool
{
    $num = wcDigitos($deQuem);
    if ($num === '' || !isset(WC_SO_NESTES_LUGARES[$num])) return true;

    /* O privado nunca está na lista, e isso é proposital: "só nestes
       grupos" inclui não falar com o bot reservadamente. */
    return in_array($onde, WC_SO_NESTES_LUGARES[$num], true);
}

/**
 * Dois identificadores são a mesma pessoa?
 *
 * Compara inteiro e, não batendo, pelos últimos 8 dígitos — a mesma rede de
 * segurança que o /meucap usa pra cadastro sem DDI ou sem o 9. Aqui ela vale
 * dobrado: o número que o WhatsApp escreve numa menção nem sempre é o mesmo
 * que ele manda no `sender`.
 */
function wcMesmoNumero(string $a, string $b): bool
{
    if ($a === '' || $b === '') return false;
    if ($a === $b) return true;
    return strlen($a) >= 8 && strlen($b) >= 8 && substr($a, -8) === substr($b, -8);
}

/** O bot foi marcado nesta mensagem? */
function wcMarcaramOBot(array $m, string $texto, array $ids): bool
{
    if (!$ids) return false;

    // No texto a menção chega como "@5511999999999" — ou como o LID, que é
    // outro número. Comparo cada @número do texto com TODAS as identidades
    // conhecidas do bot, em vez de procurar uma string exata.
    if (preg_match_all('/@(\d{8,20})/', $texto, $ms)) {
        foreach ($ms[1] as $n) foreach ($ids as $id) if (wcMesmoNumero($n, $id)) return true;
    }

    // E na lista formal de marcados, que é o que a etiqueta azul usa.
    foreach (wcContextos($m) as $ctx) {
        foreach ((array)($ctx['mentionedJid'] ?? []) as $jid) {
            foreach ($ids as $id) if (wcMesmoNumero(wcDigitos($jid), $id)) return true;
        }
    }
    return false;
}

/**
 * REGISTRA O QUE VEIO NUMA MENÇÃO QUE NÃO FOI RECONHECIDA.
 *
 * O primeiro teste no grupo não funcionou e o log não tinha nada — não dava
 * pra saber se o webhook nem chegou, se o número não bateu, ou se a Evolution
 * põe a menção em outro lugar. Sem o payload na mão isso vira adivinhação.
 *
 * Só os campos de MENÇÃO, nunca o texto: o conteúdo da conversa do grupo não
 * é assunto do log de erro. E só quando há um "@" na mensagem, senão isto
 * escreveria uma linha por conversa do grupo inteiro.
 */
function wcLogMencaoNaoReconhecida(array $m, string $texto, array $ids, string $grupo, bool $registrado): void
{
    if (!str_contains($texto, '@')) return;

    $arrobas = [];
    if (preg_match_all('/@(\d{6,20})/', $texto, $ms)) $arrobas = $ms[1];

    $marcados = [];
    foreach (wcContextos($m) as $ctx) {
        foreach ((array)($ctx['mentionedJid'] ?? []) as $jid) $marcados[] = (string)$jid;
        foreach (['participant', 'participantPn'] as $k) {
            if (!empty($ctx[$k])) $marcados[] = 'citou:' . $ctx[$k];
        }
    }

    error_log('[whatsapp/mencao] nao reconhecida'
            . ' | grupo=' . $grupo . ($registrado ? ' (cadastrado)' : ' (NAO CADASTRADO)')
            . ' | bot=' . (implode('+', $ids) ?: 'DESCONHECIDO')
            . ' | @ no texto=' . (implode(',', $arrobas) ?: '-')
            . ' | mentionedJid=' . (implode(',', array_slice($marcados, 0, 6)) ?: '-'));
}

/**
 * A mensagem é uma resposta a algo que o BOT disse?
 *
 * `contextInfo.participant` é o autor da mensagem citada. Quando ela é do bot,
 * responder a ela é falar com ele — do mesmo jeito que responder alguém no
 * grupo é falar com essa pessoa.
 */
function wcResponderamAoBot(array $m, array $ids): bool
{
    if (!$ids) return false;

    foreach (wcContextos($m) as $ctx) {
        $doBot = false;
        foreach (['participantPn', 'participantAlt', 'participant', 'remoteJid'] as $k) {
            foreach ($ids as $id) {
                if (wcMesmoNumero(wcDigitos($ctx[$k] ?? ''), $id)) { $doBot = true; break 2; }
            }
        }
        if (!$doBot) continue;

        /* SÓ CONTINUA CONVERSA QUEM ESTAVA CONVERSANDO.
           Responder a uma mensagem do bot passou a ser um jeito de falar com
           ele — e isso pegou demais: alguém respondeu "joga o Maxey no meu
           peito" na saída de um /time, que é uma tabela, e o bot entrou na
           brincadeira como se fosse pergunta.

           Comando comum é boletim, não conversa: a resposta a ele quase sempre
           é comentário entre as pessoas do grupo. O que é conversa é a resposta
           do /duvida — e ela é reconhecível, começa com 💬. Sem esse selo, o
           bot fica quieto e quem quiser falar com ele marca o @. */
        $citada = $ctx['quotedMessage'] ?? null;
        $texto  = is_array($citada) ? wcTextoDaMensagem($citada) : '';
        if ($texto !== '' && !str_starts_with(ltrim($texto), '💬')) return false;

        return true;
    }
    return false;
}

/**
 * A Evolution reentrega o evento quando o webhook demora ou devolve erro — e
 * também manda messages.upsert mais de uma vez em alguns casos. Sem trava, o
 * mesmo /cap seria respondido duas, três vezes. Guardo o id da mensagem: quem
 * já passou por aqui não passa de novo.
 */
$pdo->exec("CREATE TABLE IF NOT EXISTS whatsapp_msgs_vistas (
    msg_id VARCHAR(96) NOT NULL PRIMARY KEY,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_criado (criado_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function wcMensagemInedita(PDO $pdo, string $msgId): bool
{
    if ($msgId === '') return true;   // sem id não dá pra deduplicar
    try {
        $st = $pdo->prepare("INSERT IGNORE INTO whatsapp_msgs_vistas (msg_id) VALUES (?)");
        $st->execute([$msgId]);
        return $st->rowCount() > 0;
    } catch (Throwable $e) {
        error_log('[whatsapp] dedupe: ' . $e->getMessage());
        return true;
    }
}

// A tabela só serve pra deduplicar o que chegou agora; nada aqui vale pra
// ontem. Limpo de vez em quando pra não crescer sem fim.
if (random_int(1, 50) === 1) {
    $pdo->exec("DELETE FROM whatsapp_msgs_vistas WHERE criado_em < NOW() - INTERVAL 2 DAY");
}

$dados = $evento['data'] ?? [];
// A Evolution manda ora um objeto, ora uma lista de mensagens.
$mensagens = isset($dados['key']) ? [$dados] : (is_array($dados) ? $dados : []);

$gruposPermitidos = whatsappGruposDeComando($pdo);
$respondidas = 0;

/* ANTES DO LAÇO, e não dentro dele.
   O número do bot é aprendido, entre outras fontes, das mensagens que o
   PRÓPRIO bot mandou (fromMe) — e essas o laço descarta na primeira linha.
   Aprendendo aqui, um evento só de fromMe (que é o mais comum logo depois de
   ele responder) também ensina. */
$idsDoBot = wcNumeroDoBot($pdo, $evento, $mensagens);

foreach ($mensagens as $m) {
    if (!is_array($m) || !isset($m['key'])) continue;

    // Mensagem do próprio bot: ignorar, senão ele responde a si mesmo.
    if (!empty($m['key']['fromMe'])) continue;

    $de = (string)($m['key']['remoteJid'] ?? '');

    // Anota o grupo antes de decidir se atende. O id de grupo do WhatsApp é
    // um número de 18 dígitos que ninguém tem como digitar de cabeça, e é
    // justamente ele que o cadastro pede — sem essa anotação, habilitar um
    // grupo novo virava caça ao JID no log da Evolution.
    whatsappAnotarGrupoVisto($pdo, $de, $m);

    // Arquiva pro Painel do Bot ANTES do filtro de comando: o painel mostra
    // a conversa, não só o que virou `/comando`. Não grava nada enquanto a
    // captura estiver desligada, que é como ela nasce.
    whatsappGravarConversa($pdo, $de, $m, wcRemetenteDaMensagem($m));

    /* Antes de decidir o que fazer com a mensagem: se ela cita uma resposta
 nossa, é a chance de aprender o LID do bot. Roda em toda mensagem
       citada, inclusive nas que não são pra ele — quem responde "kkkk" numa
       resposta do bot ensina tanto quanto quem faz pergunta. */
    wcAprenderLidPelaCitacao($pdo, $m, $de, $idsDoBot);

    $texto = wcTextoDaMensagem($m['message'] ?? []);
    // Reação (segurar a mensagem e escolher o emoji) chega em outro campo.
    if ($texto === '' && !empty($m['message']['reactionMessage']['text'])) {
        $texto = trim((string)$m['message']['reactionMessage']['text']);
    }
    if ($texto === '') continue;

    /* ✅ E ❌ NO LEILÃO DO WHATSAPP.
       No grupo, só vira /aceitar ou /recusar se quem mandou é o DONO do leilão
       aberto ali e há proposta esperando resposta — ✅ e ❌ aparecem na conversa
       o tempo todo, e o bot não pode sair decidindo leilão por isso. Qualquer
       outro caso segue em silêncio. No privado vira /leilao aceitar|recusar. */
    require_once __DIR__ . '/../backend/leilao_whats.php';
    $emojiLeilao = lwEmojiDecisao($texto);
    if ($emojiLeilao !== null) {
        if (!str_ends_with($de, '@g.us')) {
            $texto = '/leilao ' . $emojiLeilao;
        } elseif (lwVendedorComVezNoGrupo($pdo, wcRemetenteDaMensagem($m), $de)) {
            $texto = '/' . $emojiLeilao;
        } else {
            continue;
        }
    }

    /* CONVERSA PARTICULAR: só /leilao.
       É por aqui que se abre leilão e se manda proposta (backend/leilao_whats.php).
       Qualquer outra coisa no privado segue ignorada — o bot não vira consulta
       ao banco da liga fora dos grupos cadastrados. */
    if (!str_ends_with($de, '@g.us')) {
        if (!preg_match('~^/(leil[aã]o|oferta)(\s|$)~iu', $texto)) {
            /* ── NO PRIVADO, SÓ COMANDO ──────────────────────────────────
               O privado atendia /leilao e o modo professor (duvida_professor),
               que era conversa solta. Com o /duvida desligado, conversa solta
               não existe mais em lugar nenhum: texto sem barra aqui é ignorado
               igual ao do grupo.

               Em troca, o GM cadastrado usa os comandos no privado (20/10/2026),
               com a liga do cadastro no lugar da liga do grupo. Desde 23/12/2026
               as CONSULTAS aqui são só de quem tem time na ELITE.

               Comando de admin não escapa por aqui: botAdminGrupoLiberado()
               recusa na primeira linha quando o jid não é de grupo, então /ok,
               /abrir, /fechar e o painel inteiro seguem só no grupo marcado. */
            if ($texto === '' || $texto[0] !== '/') continue;

            $jidPv = lwJidDaConversaPrivada($m, $de);

            /* Sem telefone não há cadastro, e sem cadastro não há atendimento:
               o privado não vira consulta aberta ao banco da liga. O LID é o
               caso em que o WhatsApp não manda o número — o silêncio aqui é
               proposital, porque responder "não te achei" a quem está com o
               cadastro certo manda a pessoa procurar defeito onde não tem. */
            if (!wcEhGmCadastrado($pdo, $jidPv)) continue;

            /* Quem tem lugar marcado não fala nem aqui. @see WC_SO_NESTES_LUGARES */
            if (!wcPodeUsarComandoAqui($jidPv, $de)) {
                error_log('[whatsapp] ' . wcDigitos($jidPv) . ' não usa comando no privado'
                        . ' (fora dos lugares combinados)');
                continue;
            }

            /* CONSULTA AQUI É SÓ DA ELITE; os demais ficam com os comandos de
               ação. O aviso tem nome próprio na fila e não gasta o teto do dia:
               errar um /jogador não pode tirar de ninguém o /atualizarelenco.
               @see WC_PRIVADO_TODAS_LIGAS */
            if (!wcPodeNoPrivado($pdo, $jidPv, wcNomeDoComando($texto))) {
                $stAviso = $pdo->prepare("SELECT COUNT(*) FROM whatsapp_fila
                                           WHERE tipo = 'comando' AND destino = ? AND comando = 'so-elite'
                                             AND created_at >= CURDATE()");
                $stAviso->execute([$de]);
                if ((int)$stAviso->fetchColumn() >= WC_PRIVADO_AVISOS_DIA) continue;
                if (!wcMensagemInedita($pdo, (string)($m['key']['id'] ?? ''))) continue;
                whatsappEnfileirar($pdo, $de, wcAvisoPrivadoElite(), false, 'comando', null, null, $jidPv, 'so-elite');
                $respondidas++;
                continue;
            }

            /* O TETO DO DIA, por pessoa. Conta as respostas já enfileiradas
               pra este número hoje: uma resposta por comando atendido.
               @see WC_PRIVADO_LIMITE_DIA */
            $stDia = $pdo->prepare("SELECT COUNT(*) FROM whatsapp_fila
                                     WHERE tipo = 'comando' AND destino = ?
                                       AND COALESCE(comando, '') <> 'so-elite'
                                       AND created_at >= CURDATE()");
            $stDia->execute([$de]);
            $hoje = (int)$stDia->fetchColumn();
            if ($hoje > WC_PRIVADO_LIMITE_DIA) continue;   // já avisou: silêncio

            if (!wcMensagemInedita($pdo, (string)($m['key']['id'] ?? ''))) continue;

            /* O aviso sai UMA VEZ. Ele próprio entra na fila como resposta, e
               é isso que leva a conta a passar do teto — da próxima mensagem
               em diante o `continue` acima já cala. */
            if ($hoje === WC_PRIVADO_LIMITE_DIA) {
                whatsappEnfileirar($pdo, $de, 'Por hoje chega: são ' . WC_PRIVADO_LIMITE_DIA
                    . " comandos por dia aqui no privado.\nAmanhã zera. No grupo não tem esse limite.",
                    false, 'comando', null, null, $jidPv, 'limite');
                $respondidas++;
                continue;
            }

            $resposta = wcResponderComando($pdo, $texto, wcLigaDeQuemPerguntou($pdo, $jidPv),
                                           $jidPv, '', 'comando', $m['fba_midia'] ?? null);
            /* No grupo o comando desconhecido fica em silêncio pra não
               atrapalhar a conversa; aqui a conversa é só com ele. */
            if ($resposta === null) $resposta = 'Não conheço esse comando. Manda /ajuda pra ver a lista.';
            if ($resposta !== '') {
                whatsappEnfileirar($pdo, $de, $resposta, false, 'comando', null, null, $jidPv, wcNomeDoComando($texto));
                $respondidas++;
            }
            continue;
        }

        $stFreio = $pdo->prepare("SELECT COUNT(*) FROM whatsapp_fila
                                  WHERE tipo = 'leilao' AND destino = ? AND created_at > NOW() - INTERVAL 1 MINUTE");
        $stFreio->execute([$de]);
        if ((int)$stFreio->fetchColumn() >= 8) continue;
        if (!wcMensagemInedita($pdo, (string)($m['key']['id'] ?? ''))) continue;

        require_once __DIR__ . '/../backend/leilao_whats.php';
        $quem = lwJidDaConversaPrivada($m, $de);
        $resposta = lwComandoPrivado($pdo, $texto, $quem);
        if ($resposta !== '') {
            whatsappEnfileirar($pdo, $de, $resposta, false, LEILAO_BOT_TIPO, null, null, $quem, 'leilao');
            $respondidas++;
        }
        continue;
    }

    /* UM JEITO SÓ DE FALAR COM ELE: a barra.
       Marcar o bot (@) e responder uma mensagem dele entravam como /duvida —
       o comando que aceitava pergunta em português. Com o /duvida desligado
       (@see WC_DUVIDA_LIGADA), os dois saíram junto: conversa de grupo sem
       barra passa direto, e ele não responde nem pra dizer que está quieto.

       O gatilho continua aqui porque a coluna existe na fila e porque é o que
       volta a distinguir conversa de comando no dia em que religarem.

       O código das três portas segue inteiro — wcMarcaramOBot,
       wcResponderamAoBot e wcLogMencaoNaoReconhecida continuam no
       whatsapp-comandos.php, esperando. */
    $gatilho = 'comando';

    /* AS DUAS PORTAS DA CONVERSA, RELIGADAS EM 09/11/2026.
       Marcar o bot (@) e responder uma resposta dele voltam a valer — mas pro
       PAPO (backend/bot_papo.php), que é curto e de pessoa pra pessoa, não pro
       /duvida de antes, que respondia textão de edital e foi desligado por isso.

       Comando continua sendo comando: quem digita barra passa direto por aqui e
       não gasta modelo nenhum. Era o pedido explícito — o @ fala, o / consulta. */
    if ($texto[0] !== '/') {
        require_once __DIR__ . '/../backend/bot_papo.php';
        $ligaAqui = $gruposPermitidos[$de]['liga'] ?? null;
        if (!papoGrupoLiberado($pdo, $de, $ligaAqui)) continue;
        /* A NOTA QUE O GRUPO DÁ DE GRAÇA: se alguém falou logo depois de uma resposta
           do bot, isso diz se ele acertou ou passou batido. O texto é lido aqui e
           descartado — fica só o rótulo. @see papoAnotarReacao */
        papoAnotarReacao($pdo, $de, $texto);
        /* Marcar o bot e responder o bot não valem o mesmo: quem marca está falando
           COM ele; quem responde pode estar só comentando com o grupo. @see papoMereceResposta */
        $papoViaMencao = wcMarcaramOBot($m, $texto, $idsDoBot);
        if (!$papoViaMencao && !papoResponderamAoPapo($pdo, $m, $idsDoBot, $de)) continue;
        $gatilho = 'papo';
    }

    // Só os grupos cadastrados. Sem isso, qualquer conversa privada que
    // chegasse na instância viraria consulta ao banco da liga.
    //
    // A exceção é /quizaqui, e ela existe por necessidade: o comando serve pra
    // CADASTRAR o grupo, então exigir que ele já esteja cadastrado seria pedir
    // a chave que está trancada dentro. Ele não lê nada do banco da liga — só
    // confere se quem digitou é admin e grava o destino do quiz.
    // O /adminaqui entra pela mesma porta e pelo mesmo motivo: ele é o comando
    // que CADASTRA o grupo de admin, e exigir grupo já cadastrado seria pedir
    // a chave que está trancada dentro. Os dois conferem admin por conta.
    $cmdCru = strtolower(ltrim(explode(' ', trim($texto))[0], '/'));
    $ehQuizAqui = in_array($cmdCru, ['quizaqui', 'adminaqui'], true);
    if (!isset($gruposPermitidos[$de]) && !$ehQuizAqui) continue;

    // Freio contra enxurrada — alguém segurando o comando, ou a Evolution
    // despejando um backlog inteiro depois de ficar fora do ar.
    //
    // Conta só ESTE grupo. Era global, e doze comandos num grupo calavam o bot
    // em todos os outros.
    //
    // E vem ANTES de marcar a mensagem como vista. Na ordem antiga o comando
    // barrado já tinha sido registrado, então um reenvio da Evolution o
    // ignorava por "já visto": quem digitou /time lakers não era respondido
    // naquele momento nem nunca, e o único rastro era uma linha no log.
    $stFreio = $pdo->prepare("SELECT COUNT(*) FROM whatsapp_fila
                              WHERE tipo = 'comando' AND destino = ?
                                AND created_at > NOW() - INTERVAL 1 MINUTE");
    $stFreio->execute([$de]);
    if ((int)$stFreio->fetchColumn() >= 12) {
        error_log('[whatsapp] limite de comandos por minuto atingido no grupo ' . $de);
        continue;   // outros grupos seguem atendidos
    }

    // Só depois de saber que é comando E que passou do freio: não vale poluir
    // a tabela com toda conversa do grupo, nem queimar o id de quem foi barrado.
    if (!wcMensagemInedita($pdo, (string)($m['key']['id'] ?? ''))) continue;

    // Quem falou. Sem isso não existe placar — só resposta solta.
    $deQuem = wcRemetenteDaMensagem($m);

    // Quando só vem LID, nenhum comando que depende de saber quem é a pessoa
    // vai funcionar, e o sintoma ("não achei seu cadastro") aponta pro lugar
    // errado — o dono do número vai conferir o cadastro dele, que está certo.
    // Uma linha no log é o que separa "o telefone está errado" de "a Evolution
    // parou de mandar o telefone".
    if (str_contains($deQuem, '@lid')) {
        error_log('[whatsapp] remetente veio só como LID (' . $deQuem . ') no grupo ' . $de
                . ' — sem telefone, os comandos "meus" não acham o cadastro');
    }

    /* Quem tem lugar marcado. @see WC_SO_NESTES_LUGARES */
    if (!wcPodeUsarComandoAqui($deQuem, $de)) {
        error_log('[whatsapp] ' . wcDigitos($deQuem) . ' não usa comando em ' . $de
                . ' (fora dos lugares combinados)');
        continue;
    }

    // A liga do grupo vira contexto: no Chat Off da NEXT, /classificacao sem
    // argumento responde a NEXT em vez de assumir ELITE.
    // A foto de /atualizarelenco chega colada pelo relay em fba_midia. @see backend/elenco_foto.php
    if ($gatilho === 'papo') {
        /* O @ não vai pro switch de comandos: vai pro papo. O texto chega com o
           "@numero" do bot no meio e ele é tirado aqui — pro modelo aquilo é uma
           sequência de dígitos, e já custou uma lembrança gravada com o número no
           lugar do nome (ver wcAplicarApelidos). */
        $resposta = papoResponder($pdo, $gruposPermitidos[$de]['liga'] ?? '',
                                  trim(preg_replace('/@\d{8,20}/', '', $texto)),
                                  wcDigitos($deQuem), $de, papoTextoCitado($m), $papoViaMencao);
        if ($resposta === null || $resposta === '') continue;   // sem resposta: silêncio
        whatsappEnfileirar($pdo, $de, $resposta, true, 'comando', null, null, $deQuem, 'papo');
        $respondidas++;
        continue;
    }

    $resposta = wcResponderComando($pdo, $texto, $gruposPermitidos[$de]['liga'] ?? null, $deQuem, $de, $gatilho, $m['fba_midia'] ?? null);
    if ($resposta === null) continue;   // comando desconhecido: silêncio
    if ($resposta === '') continue;     // atendido em silêncio (voto de quiz)

    /* Comando demorado (o /duvida fala com o modelo) pode ter custado a
       conexão com o banco. Este $pdo segue vivo pro resto do laço: a próxima
       mensagem do mesmo lote também precisa dele. */
    $pdo = dbRevive($pdo);

    /* QUEM PEDIU E O QUÊ ficam gravados junto da resposta.
       Sem isso a fila só dizia em que grupo o bot falou: não dava pra montar
       um ranking de quem mais usa, e o comando tinha que ser adivinhado pelo
       formato do texto da resposta. $deQuem já estava aqui, calculado pros
       comandos "meus" — só não era guardado. */
    whatsappEnfileirar($pdo, $de, $resposta, true, 'comando', null, null,
                       $deQuem, wcNomeDoComando($texto));
    $respondidas++;
}

echo json_encode(['ok' => true, 'respondidas' => $respondidas]);
