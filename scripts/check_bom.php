<?php
if (php_sapi_name() !== 'cli') { http_response_code(403); exit('Forbidden'); }
$root = dirname(__DIR__);
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
$bad = [];
foreach ($it as $file) {
    if (!$file->isFile()) continue;
    if (pathinfo($file->getFilename(), PATHINFO_EXTENSION) !== 'php') continue;
    if (strpos($file->getPathname(), DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR) !== false) continue;
    $h = fopen($file->getPathname(), 'rb');
    $b = fread($h, 3);
    fclose($h);
    if ($b === "\xEF\xBB\xBF") $bad[] = $file->getPathname();
}
if ($bad) {
    echo "BOM detectado:\n";
    foreach ($bad as $f) echo "  $f\n";
    exit(1);
}
echo "Sin BOM en archivos PHP.\n";
