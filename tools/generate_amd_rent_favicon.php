<?php

/** Eseguire con PHP CLI e GD con supporto WebP. Il favicon.ico alla radice è condiviso con ERA. */
if (PHP_SAPI !== 'cli' || !function_exists('imagecreatefromwebp')) {
    throw new RuntimeException('Servono PHP CLI e GD con supporto WebP.');
}

$images = dirname(__DIR__).'/public/images';
$car = imagecreatefromwebp($images.'/amd-rent-car-motion-v1-1200.webp');
if (!$car) throw new RuntimeException('Impossibile leggere l’auto AMD Rent.');

/** Elimina solo i margini completamente trasparenti prima di centrare la vettura nel quadrato. */
$left = imagesx($car);
$top = imagesy($car);
$right = $bottom = -1;
for ($y = 0; $y < imagesy($car); $y++) {
    for ($x = 0; $x < imagesx($car); $x++) {
        if ((imagecolorat($car, $x, $y) >> 24) === 127) continue;
        $left = min($left, $x);
        $right = max($right, $x);
        $top = min($top, $y);
        $bottom = max($bottom, $y);
    }
}
if ($right < 0) throw new RuntimeException('Auto AMD Rent non visibile.');

$width = $right - $left + 1;
$height = $bottom - $top + 1;
$side = max($width, $height);
$tile = imagecreatetruecolor($side, $side);
imagealphablending($tile, false);
imagefill($tile, 0, 0, imagecolorallocatealpha($tile, 0, 0, 0, 127));
imagecopy($tile, $car, intdiv($side - $width, 2), intdiv($side - $height, 2), $left, $top, $width, $height);

foreach ([16, 32, 96, 180] as $size) {
    $icon = imagecreatetruecolor($size, $size);
    imagealphablending($icon, false);
    imagesavealpha($icon, true);
    imagecopyresampled($icon, $tile, 0, 0, 0, 0, $size, $size, $side, $side);
    if (!imagepng($icon, "$images/amd-rent-favicon-v1-$size.png", 9)) {
        throw new RuntimeException("Scrittura della favicon da $size px non riuscita.");
    }
}
