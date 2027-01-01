<?php

error_reporting(E_ALL | E_NOTICE);

$debug = [
    'raw'  => file_get_contents('php://input'),
    'json' => json_decode(file_get_contents('php://input'), true),
    'post' => $_POST,
    'file' => $_FILES,
];
register_shutdown_function('exit_log', $debug);

function exit_log($debug)
{
    $output            = ob_get_contents();
    $debug['response'] = json_decode($output, true) ?: $output;
    // отладочный дамп запросов идёт в stderr процесса (docker -> Vector -> Loki),
    // файла /logs/requests больше нет
    error_log(var_export($debug, true));
}
