<?php
// Test bootstrap of the factory's sandbox: Nextcloud's classes and the app's dependencies come from the
// image, the app and its tests from the checkout (the directory the tests are started in).
define('PHPUNIT_RUN', 1);

require_once '/opt/nextcloud/lib/composer/autoload.php';
require_once '/opt/nextcloud/3rdparty/autoload.php';

$loader = require '/opt/pico/vendor/autoload.php';
$loader->setPsr4('OCA\\CMSPico\\Tests\\', getcwd() . '/tests');
$loader->setPsr4('OCA\\CMSPico\\', getcwd() . '/lib');
