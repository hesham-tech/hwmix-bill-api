<?php

// Read a locally built manifest through Laravel itself without booting the application or .env.
require dirname(__DIR__, 2).'/vendor/autoload.php';

$root = dirname(__DIR__, 2);
$app = new Illuminate\Foundation\Application($root);
$app->usePublicPath($root.'/public');
$vite = new Illuminate\Foundation\Vite();
$vite->createAssetPathsUsing(fn ($path) => 'http://127.0.0.1/'.$path);
foreach (['resources/js/app.js', 'resources/css/app.css'] as $entry) {
    $url = $vite->asset($entry);
    if (!str_starts_with($url, 'http://127.0.0.1/build/assets/')) throw new RuntimeException('Unexpected manifest path');
    $path = $root.'/public/'.substr($url, strlen('http://127.0.0.1/'));
    if (!is_file($path) || filesize($path) === 0) throw new RuntimeException('Missing built entry');
}
echo "Laravel resolved both built entries without application bootstrap.\n";
