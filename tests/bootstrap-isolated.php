<?php
$root = dirname(__DIR__);
// Resolve application classes from this checkout when vendor is a local junction.
$loader = require $root.'/vendor/autoload.php';
$loader->setPsr4('App\\', [$root.'/app']);
$loader->setPsr4('Modules\\', [$root.'/Modules']);
$loader->setPsr4('Tests\\', [$root.'/tests']);

$map = [];
foreach ($loader->getClassMap() as $class => $path) {
    foreach (['App\\' => 'app/', 'Modules\\' => 'Modules/', 'Tests\\' => 'tests/'] as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $candidate = $root.'/'.$dir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($candidate)) $map[$class] = $candidate;
        }
    }
}
$loader->addClassMap($map);
