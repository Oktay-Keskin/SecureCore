<?php
require_once '/etc/securecore/guard.php';

sc_require_admin();

header('Content-Type: text/html; charset=UTF-8');

readfile('/var/www/securecore/index.html');
