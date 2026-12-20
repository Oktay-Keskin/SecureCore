<?php
/* SecureCore: çalışan portalı çıkışı (POST + CSRF; ayrıntı lib/login.php → sc_logout). */
require_once '/etc/securecore/auth.php';
require_once '/etc/securecore/lib/login.php';

sc_logout('portal', '/portal/login.php');
