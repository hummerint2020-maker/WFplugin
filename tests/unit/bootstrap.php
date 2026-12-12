<?php
// Unit tests cover the pure classes in src/ and need no WordPress.
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__, 2) . '/workforce-one/src/autoload.php';
// Like WordPress (wp-settings.php), so date arithmetic in src/ runs as on a site.
date_default_timezone_set('UTC');
