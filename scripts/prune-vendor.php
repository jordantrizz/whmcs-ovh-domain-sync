<?php
/**
 * Composer post-install/update hook: drop the parts of vendored packages the
 * module never loads (upstream tests, examples, CI files), so they are not
 * committed or shipped. ovh/ovh's tests hold placeholder keys that secret
 * scanners flag.
 */

$vendor = dirname(__DIR__) . '/modules/registrars/ovhsync/vendor';
$prune = array(
    'ovh/ovh/tests',
    'ovh/ovh/examples',
    'ovh/ovh/scripts',
    'ovh/ovh/img',
    'ovh/ovh/.github',
    'ovh/ovh/.gitignore',
);

function prune_remove($path)
{
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                prune_remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
}

foreach ($prune as $relative) {
    $path = $vendor . '/' . $relative;
    if (file_exists($path)) {
        prune_remove($path);
        echo "pruned vendor/$relative\n";
    }
}
