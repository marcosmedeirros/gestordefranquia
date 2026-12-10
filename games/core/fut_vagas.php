<?php
/**
 * O MERCADO DE TÉCNICOS: vagas, candidaturas e propostas durante o ano.
 *
 * O jogo já tinha as duas pontas disso — convite de clube maior na virada
 * (futPropostasDeEmprego) e demissão por ir mal (futPressaoNoCargo, e as
 * duas metas falhadas no fim do ano). Faltava o meio: os outros clubes
 * demitirem os técnicos DELES durante a temporada, e o jogador poder bater
 * na porta de um clube vago em vez de só esperar alguém ligar.
 *
 * ── TUDO AQUI É SORTEADO A PARTIR DA TEMPORADA E DA RODADA ───────────
 * Nada de mt_rand. A tela relê o estado a cada carregamento, e um sorteio
 * feito na hora da leitura faria a lista de vagas mudar a cada F5 — foi
 * exatamente o bug que a nota do jogador tinha (ver fut_partida.php). Toda
 * decisão aqui sai de um crc32 de uma chave estável, então a mesma rodada
 * dá sempre o mesmo resultado, e só muda quando a rodada muda.
 */
declare(strict_types=1);

/** Quantas vagas podem estar abertas ao mesmo tempo. */
const FUT_VAGAS_MAX = 5;

/** Quantas rodadas um clube espera antes de responder a um pedido. */
const FUT_VAGA_RESPOSTA_MIN = 2;
const FUT_VAGA_RESPOSTA_MAX = 4;

/** Quantas rodadas uma vaga fica aberta antes de o clube achar outro. */
const FUT_VAGA_DURACAO_MIN = 6;
const FUT_VAGA_DURACAO_MAX = 11;

/** Em quantos pedidos ele pode estar esperando resposta ao mesmo tempo. */
const FUT_CANDIDATURAS_MAX = 2;

/**
 * Um número de 0 a 99, sempre o mesmo para a mesma chave.
 *
 * É o dado do mercado. Usar crc32 em vez de mt_rand é o que faz a lista de
 * vagas ser a mesma quando a pessoa recarrega a página.
 */
function futVagaDado(string $chave): int
{
    return (int)(crc32('vaga|' . $chave) % 100);
}

/** A mesma ideia, mas devolvendo um número dentro de uma faixa. */
function futVagaEntre(string $chave, int $min, int $max): int
{
    if ($max <= $min) return $min;
    return $min + (int)(crc32('faixa|' . $chave) % ($max - $min + 1));
}

/**
 * O TETO DE FORÇA QUE A REPUTAÇÃO ALCANÇA.
 *
 * É a mesma régua de futClubesParaComecar e futPropostasDeEmprego, repetida
 * aqui de propósito: se as três divergirem, o jogo mostra uma vaga que
 * recusa o pedido depois, e isso parece bug mesmo quando é regra.
 */
function futVagaTetoDaReputacao(int $reputacao): int
{
    return match (true) {
        $reputacao >= 80 => 100,
        $reputacao >= 60 => 86,
        $reputacao >= 45 => 80,
        $reputacao >= 30 => 72,
        $reputacao >= 18 => 64,
        default          => 58,
    };
}

/**
 * QUANTAS RODADAS JÁ SE PASSARAM NA CARREIRA.
 *
 * O relógio do mercado não pode ser a rodada da temporada, que volta a zero
 * todo ano: as vagas precisam de um tempo que só anda pra frente, senão uma
 * vaga aberta na rodada 40 "fecharia" sozinha na virada do ano.
 */
function futVagaRelogio(array $estado): int
{
    return ((int)($estado['temporada'] ?? 1) * 1000) + (int)($estado['rodada'] ?? 0);
}

/**
 * O MUNDO MEXE: abre vaga, fecha vaga vencida e responde quem pediu.
 *
 * Roda uma vez por rodada jogada. Devolve o estado e o que aconteceu, pra
 * tela poder contar ("o Bahia demitiu o técnico", "o Sport recusou você").
 *
 * @return array ['estado'=>array, 'noticias'=>array]
 */
function futVagasPassarRodada(array $estado, array $clubes): array
{
    $agora = futVagaRelogio($estado);
    $noticias = [];

    $estado['vagas'] = is_array($estado['vagas'] ?? null) ? $estado['vagas'] : [];
    $estado['candidaturas'] = is_array($estado['candidaturas'] ?? null) ? $estado['candidaturas'] : [];

    /* ── 1. As vagas que o tempo fechou ─────────────────────────────── */
    foreach ($estado['vagas'] as $nome => $v) {
        if ($agora < (int)($v['fecha'] ?? 0)) continue;
        unset($estado['vagas'][$nome]);
        /* Se ele tinha pedido essa vaga, o pedido morre junto — e isso
           precisa ser DITO, senão ele fica esperando uma resposta que não
           vem mais. */
        if (isset($estado['candidaturas'][$nome])) {
            unset($estado['candidaturas'][$nome]);
            $noticias[] = $nome . ' fechou a vaga e contratou outro técnico antes de responder você.';
        }
    }

    /* ── 2. Os pedidos que venceram o prazo ─────────────────────────── */
    foreach ($estado['candidaturas'] as $nome => $c) {
        if ($agora < (int)($c['responde'] ?? 0)) continue;
        unset($estado['candidaturas'][$nome]);

        $r = futVagaDecidir($estado, $clubes, $nome, (int)($c['pedida'] ?? 0));
        if ($r['aceita']) {
            unset($estado['vagas'][$nome]);                 // a vaga agora é dele
            $estado['propostas'][] = futVagaProposta($clubes[$nome] ?? ['nome' => $nome], 'pedido');
            $noticias[] = $nome . ' aceitou sua candidatura e quer você no comando.';
        } else {
            $noticias[] = $nome . ' recusou: ' . $r['motivo'];
        }
    }

    /* ── 3. Um clube por aí demite o técnico dele ───────────────────── */
    if (count($estado['vagas']) < FUT_VAGAS_MAX) {
        $nova = futVagaSortearClube($estado, $clubes, $agora);
        if ($nova) {
            $estado['vagas'][$nova] = [
                'abriu' => $agora,
                'fecha' => $agora + futVagaEntre('dur|' . $nova . '|' . $agora,
                                                 FUT_VAGA_DURACAO_MIN, FUT_VAGA_DURACAO_MAX),
            ];
            $noticias[] = $nova . ' demitiu o técnico e está sem comando.';
        }
    }

    /* ── 4. Alguém liga sem ele ter pedido nada ─────────────────────── */
    $esp = futVagaPropostaEspontanea($estado, $clubes, $agora);
    if ($esp) {
        $estado['propostas'][] = $esp;
        $noticias[] = $esp['nome'] . ' procurou você, mesmo com contrato em dia.';
    }

    return ['estado' => $estado, 'noticias' => $noticias];
}

/**
 * QUAL CLUBE DEMITE AGORA — ou nenhum.
 *
 * Não olha a tabela dos outros de propósito: o jogo não guarda a campanha
 * clube a clube durante o ano, e carregar isso toda rodada custaria caro
 * pra uma coisa que é pano de fundo. O que importa pro jogador é que
 * existam vagas vivas pra ele pedir, não QUEM exatamente caiu.
 */
function futVagaSortearClube(array $estado, array $clubes, int $agora): ?string
{
    /* Nem toda rodada tem demissão: senão o mundo inteiro troca de técnico
       em um mês e a vaga deixa de ser notícia. */
    if (futVagaDado('abre|' . $agora) >= 32) return null;

    $meu = $estado['clube'] ?? '';
    $livres = [];
    foreach ($clubes as $c) {
        if ($c['nome'] === $meu) continue;
        if (($c['div'] ?? '') === FUT_DIV_CONVIDADO) continue;   // sem liga, sem temporada
        if (isset($estado['vagas'][$c['nome']])) continue;
        $livres[] = $c['nome'];
    }
    if (!$livres) return null;

    sort($livres);   // a ordem do catálogo não é garantida; o sorteio precisa de uma fila fixa
    return $livres[crc32('quem|' . $agora) % count($livres)];
}

/**
 * O CLUBE ACEITA O PEDIDO?
 *
 * Três coisas pesam, e nessa ordem: se a reputação alcança o clube, o
 * tamanho do salto que ele está tentando dar, e a sorte. Um técnico de
 * reputação 20 pode pedir o Palmeiras — e vai ouvir não.
 */
function futVagaDecidir(array $estado, array $clubes, string $nome, int $pedida): array
{
    $c = $clubes[$nome] ?? null;
    if (!$c) return ['aceita' => false, 'motivo' => 'o clube não existe mais na sua lista.'];

    $rep = (int)($estado['tecnico']['reputacao'] ?? 0);
    $forca = (int)($c['forca'] ?? 50);
    $teto = futVagaTetoDaReputacao($rep);

    if ($forca > $teto) {
        return ['aceita' => false,
                'motivo' => 'acharam seu currículo curto demais pro tamanho do clube.'];
    }

    /* Quanto mais perto do teto, mais difícil. Pedir um clube bem dentro do
       que a reputação alcança é quase certo; pedir o maior que ela alcança
       é moeda no ar — que é o que faz a reputação valer alguma coisa. */
    $folga = $teto - $forca;                       // 0 = no limite, 40+ = sobra
    $chance = min(92, 42 + $folga * 3);

    /* Quem está desempregado é menos exigente de ambos os lados: o clube
       precisa de técnico e ele precisa de clube. */
    if (($estado['fase'] ?? '') === 'desempregado') $chance += 12;

    $dado = futVagaDado('dec|' . $nome . '|' . $pedida . '|' . $rep);
    if ($dado < $chance) return ['aceita' => true, 'motivo' => ''];

    return ['aceita' => false,
            'motivo' => $folga <= 6
                ? 'preferiram um nome mais rodado — você ficou perto.'
                : 'escolheram outro candidato.'];
}

/** O formato de proposta que a tela do Início já sabe mostrar. */
function futVagaProposta(array $clube, string $origem): array
{
    return [
        'nome'   => $clube['nome'] ?? '?',
        'div'    => $clube['div'] ?? '',
        'forca'  => (int)($clube['forca'] ?? 50),
        'escudo' => $clube['escudo'] ?? '',
        'origem' => $origem,              // 'pedido' | 'espontanea'
    ];
}

/**
 * O CLUBE QUE LIGA DO NADA, com ele empregado e sem ter pedido.
 *
 * Tem que ser raro: é o prêmio de estar indo bem, e prêmio que cai toda
 * semana vira salário. Só acontece com reputação construída, só vem de
 * clube maior que o atual, e só quando não há nada em cima da mesa.
 */
function futVagaPropostaEspontanea(array $estado, array $clubes, int $agora): ?array
{
    if (($estado['fase'] ?? '') === 'desempregado') return null;   // aí é a aba Vagas que serve
    if (!empty($estado['propostas'])) return null;                 // uma de cada vez

    $rep = (int)($estado['tecnico']['reputacao'] ?? 0);
    if ($rep < 25) return null;                                    // ninguém liga pra quem não tem nome

    /* 4 em 100 por rodada. Numa temporada de ~50 jogos dá uma ligação a cada
       dois anos e pouco — raro o bastante pra ser notícia quando acontece. */
    if (futVagaDado('esp|' . $agora . '|' . $rep) >= 4) return null;

    $meu = $clubes[$estado['clube'] ?? ''] ?? null;
    $minha = (int)($meu['forca'] ?? 50);
    $teto = futVagaTetoDaReputacao($rep);

    $alvos = [];
    foreach ($clubes as $c) {
        if ($c['nome'] === ($estado['clube'] ?? '')) continue;
        if (($c['div'] ?? '') === FUT_DIV_CONVIDADO) continue;
        if ((int)$c['forca'] > $teto) continue;
        if ((int)$c['forca'] <= $minha + 2) continue;              // só vale se for subir
        $alvos[] = $c;
    }
    if (!$alvos) return null;

    usort($alvos, fn($a, $b) => $b['forca'] <=> $a['forca'] ?: strcmp($a['nome'], $b['nome']));
    $topo = array_slice($alvos, 0, 8);
    return futVagaProposta($topo[crc32('espq|' . $agora) % count($topo)], 'espontanea');
}

/**
 * AS VAGAS QUE ELE VÊ NA ABA, já com o que a tela precisa saber.
 *
 * Mostra TODAS as vagas abertas, inclusive as fora do alcance dele — mas
 * dizendo quais são. Esconder as grandes tiraria a única régua visível de
 * progresso que a aba tem: voltar aqui em três temporadas e ver que agora
 * dá pra pedir o que antes nem aparecia.
 */
function futVagasDisponiveis(array $estado, array $clubes): array
{
    $rep = (int)($estado['tecnico']['reputacao'] ?? 0);
    $teto = futVagaTetoDaReputacao($rep);
    $agora = futVagaRelogio($estado);

    $out = [];
    foreach (($estado['vagas'] ?? []) as $nome => $v) {
        $c = $clubes[$nome] ?? null;
        if (!$c) continue;
        $forca = (int)($c['forca'] ?? 50);
        $pedido = $estado['candidaturas'][$nome] ?? null;
        $out[] = [
            'nome'     => $nome,
            'div'      => $c['div'] ?? '',
            'forca'    => $forca,
            'escudo'   => $c['escudo'] ?? '',
            'alcance'  => $forca <= $teto,
            'pedido'   => $pedido !== null,
            'responde' => $pedido ? max(0, (int)$pedido['responde'] - $agora) : null,
            'fecha'    => max(0, (int)($v['fecha'] ?? 0) - $agora),
        ];
    }
    /* Os maiores primeiro, que é a ordem em que a pessoa olha — e os que ela
       alcança na frente dos que não alcança. */
    usort($out, fn($a, $b) => ($b['alcance'] <=> $a['alcance']) ?: ($b['forca'] <=> $a['forca']));
    return $out;
}

/**
 * ELE PEDE UMA VAGA.
 *
 * @return array ['ok'=>bool, 'motivo'=>string, 'estado'=>array]
 */
function futVagaPedir(array $estado, array $clubes, string $nome): array
{
    $nao = fn($m) => ['ok' => false, 'motivo' => $m, 'estado' => $estado];

    if (!isset($estado['vagas'][$nome]))       return $nao('Esse clube não está com a vaga aberta.');
    if (!isset($clubes[$nome]))                return $nao('Clube desconhecido.');
    if ($nome === ($estado['clube'] ?? ''))    return $nao('Você já é o técnico desse clube.');
    if (isset($estado['candidaturas'][$nome])) return $nao('Você já se candidatou e está esperando a resposta.');

    $estado['candidaturas'] = is_array($estado['candidaturas'] ?? null) ? $estado['candidaturas'] : [];
    if (count($estado['candidaturas']) >= FUT_CANDIDATURAS_MAX) {
        return $nao('Você já está esperando resposta de ' . FUT_CANDIDATURAS_MAX
                  . ' clubes. Espere um deles responder.');
    }

    $agora = futVagaRelogio($estado);
    $estado['candidaturas'][$nome] = [
        'pedida'   => $agora,
        'responde' => $agora + futVagaEntre('resp|' . $nome . '|' . $agora,
                                            FUT_VAGA_RESPOSTA_MIN, FUT_VAGA_RESPOSTA_MAX),
    ];

    return ['ok' => true, 'estado' => $estado,
            'motivo' => 'Você se candidatou ao ' . $nome . '. Eles respondem em algumas rodadas.'];
}

/**
 * A VIRADA DO ANO limpa o que não faz mais sentido.
 *
 * Vaga e candidatura são coisas de DENTRO da temporada. Levar um pedido
 * pendente pro ano seguinte deixaria o jogador esperando resposta de um
 * clube que já contratou alguém na pré-temporada.
 */
function futVagasVirarTemporada(array $estado): array
{
    $estado['vagas'] = [];
    $estado['candidaturas'] = [];
    return $estado;
}
