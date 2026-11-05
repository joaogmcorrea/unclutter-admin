<?php
// Gera as imagens-base de teste com GD. Uso: php gen.php <pasta-destino>
$out = rtrim($argv[1] ?? '.', '/');
mt_srand(42);

function photo($w, $h, $path, $q = 92) {
    $im = imagecreatetruecolor($w, $h);
    for ($y = 0; $y < $h; $y += 4) {
        for ($x = 0; $x < $w; $x += 4) {
            $c = imagecolorallocate($im, (int) ($x * 255 / $w) % 256, (int) ($y * 255 / $h) % 256, (int) (($x + $y) / 7 + mt_rand(0, 40)) % 256);
            imagefilledrectangle($im, $x, $y, $x + 3, $y + 3, $c);
        }
    }
    imagejpeg($im, $path, $q);
}

photo(3000, 2000, "$out/photo-base.jpg");
photo(800, 600, "$out/rotated-base.jpg");
photo(40, 40, "$out/small.jpg", 90);

$im = imagecreatetruecolor(1200, 800);
imagefill($im, 0, 0, imagecolorallocate($im, 240, 240, 250));
for ($i = 0; $i < 40; $i++) {
    imagefilledellipse($im, mt_rand(0, 1200), mt_rand(0, 800), mt_rand(40, 200), mt_rand(40, 200), imagecolorallocate($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
}
imagepng($im, "$out/graphic.png");
imagepng($im, "$out/logo-teste.png");

foreach ([[255, 0, 0], [0, 0, 255]] as $i => $c) {
    $g = imagecreate(200, 200);
    imagecolorallocate($g, $c[0], $c[1], $c[2]);
    imagefilledrectangle($g, 50, 50, 150, 150, imagecolorallocate($g, 255, 255, 255));
    imagegif($g, "$out/frame$i.gif");
}
imagegif($g, "$out/static.gif");
