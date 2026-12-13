<?php

declare(strict_types=1);

/*
 * Ein Update-Zip kann Dateien nur hinzufügen oder überschreiben, nicht löschen.
 * Bleiben Klassen einer alten Version liegen, kann Symfony nicht mehr starten.
 * Die Datei OBSOLETE im Paket nennt alles, was es nicht mehr gibt; hier wird es vor dem Start entfernt.
 */
(static function (string $root): void {
    $list = $root.'/OBSOLETE';
    if (!is_file($list)) {
        return;
    }
    foreach (file($list, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [] as $path) {
        if (str_contains($path, '..') || !preg_match('#^(src|config|templates|migrations|translations|public|bin)/[\w./-]+$#', $path)) {
            continue;
        }
        if (is_file($root.'/'.$path)) {
            @unlink($root.'/'.$path);
        }
    }
})(dirname(__DIR__));
