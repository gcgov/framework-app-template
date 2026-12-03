<?php
//include composer requirements
//__DIR__, not a relative path: PHP-FPM's working directory is not the script's, so a
//relative include resolves against wherever the pool was started and fails.
include_once(__DIR__ . '/../vendor/autoload.php');

$framework = new \gcgov\framework\framework();
echo $framework->runApp();
