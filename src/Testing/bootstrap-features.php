<?php

$root = getenv('MEROS_TEST_THEME_ROOT');
if (!$root || !is_file($root . '/vendor/autoload.php')) {
    throw new RuntimeException('MEROS_TEST_THEME_ROOT must point to a Meros theme with installed Composer dependencies.');
}

require $root . '/vendor/autoload.php';

// Ignore host path overrides and environment files; all writable paths belong to the fixture.
foreach (['APP', 'BOOTSTRAP', 'CONFIG', 'DATABASE', 'LANG', 'PUBLIC', 'RESOURCES', 'STORAGE', 'ENVIRONMENT'] as $type) {
    putenv('MEROS_' . $type . '_PATH');
    unset($_ENV['MEROS_' . $type . '_PATH'], $_SERVER['MEROS_' . $type . '_PATH']);
}
putenv('MEROS_ENVIRONMENT=false');
$_ENV['MEROS_ENVIRONMENT'] = $_SERVER['MEROS_ENVIRONMENT'] = 'false';

MM\Meros\Foundations\Testing\WordPress::bootstrap();
