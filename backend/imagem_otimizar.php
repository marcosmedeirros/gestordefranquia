<?php
/**
 * IMAGEM QUE CHEGA DO CELULAR NÃO VAI CRUA PRO DISCO.
 *
 * Print de celular chega com 3000 px e 10 MB; na tela ela aparece com 300.
 * Em 18/12/2026 as fotos de jogador somavam 1,8 GB na Hostinger, que cobra
 * cota — a maior com 12 MB. Aqui a imagem é reduzida pro lado maior caber em
 * $max px e regravada no MESMO formato (a extensão do arquivo e a URL no
 * banco não mudam). PNG e WEBP mantêm a transparência.
 *
 * Sem GD, ou se qualquer coisa falhar, devolve o binário original: otimizar
 * é bônus, perder a foto do GM não.
 */
function imagemOtimizar(string $binario, string $ext, int $max = 1000): string
{
    if (!function_exists('imagecreatefromstring')) return $binario;
    try {
        $info = @getimagesizefromstring($binario);
        if (!$info) return $binario;
        [$w, $h] = $info;
        // Pequena e leve: regravar só piora.
        if ($w <= $max && $h <= $max && strlen($binario) <= 400 * 1024) return $binario;

        $src = @imagecreatefromstring($binario);
        if (!$src) return $binario;

        $escala = min(1, $max / max($w, $h));
        $nw = max(1, (int) round($w * $escala));
        $nh = max(1, (int) round($h * $escala));

        $dst = imagecreatetruecolor($nw, $nh);
        $ext = strtolower($ext);
        if ($ext === 'png' || $ext === 'webp') {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        }
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        $ok = match ($ext) {
            'jpg', 'jpeg' => imagejpeg($dst, null, 85),
            'webp'        => function_exists('imagewebp') ? imagewebp($dst, null, 85) : false,
            default       => imagepng($dst, null, 9),
        };
        $novo = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);

        // Só troca se ficou menor de verdade.
        return ($ok && $novo !== '' && strlen($novo) < strlen($binario)) ? $novo : $binario;
    } catch (Throwable $e) {
        error_log('[imagem] otimizar: ' . $e->getMessage());
        return $binario;
    }
}

/**
 * Apaga uma foto de uploads/players que acabou de ser trocada — só se
 * nenhuma linha do banco ainda a cita. O quiz (opcoes.img_url) reaproveita
 * essas fotos, então "o jogador trocou de foto" não basta pra apagar.
 */
function imagemApagarSeOrfa(PDO $pdo, ?string $url): void
{
    $url = (string) $url;
    if (!preg_match('#^/uploads/players/([A-Za-z0-9._-]+)$#', $url, $m)) return;
    try {
        $like = '%' . $m[1];
        $st = $pdo->prepare("SELECT
            (SELECT COUNT(*) FROM players WHERE foto_adicional LIKE ?) +
            (SELECT COUNT(*) FROM opcoes  WHERE img_url        LIKE ?)");
        $st->execute([$like, $like]);
        if ((int) $st->fetchColumn() > 0) return;
        @unlink(__DIR__ . '/../uploads/players/' . $m[1]);
    } catch (Throwable $e) {
        // Na dúvida, fica: arquivo sobrando custa espaço, arquivo sumido quebra tela.
        error_log('[imagem] apagar órfã: ' . $e->getMessage());
    }
}
