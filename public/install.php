<?php

// Einstieg für die Installation: leitet auf den Assistenten des Workspace weiter.
$_SERVER['REQUEST_URI'] = '/install'.(isset($_SERVER['QUERY_STRING']) && '' !== $_SERVER['QUERY_STRING'] ? '?'.$_SERVER['QUERY_STRING'] : '');
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__.'/index.php';
unset($_SERVER['PATH_INFO']);

return require __DIR__.'/index.php';
