<?php

declare(strict_types=1);

// Van Damik OS API — front controller. Point the (sub)domain's document root
// at this "public" folder. If your host forces public_html, see
// docs/PANDUAN-SETUP.md (bagian "cPanel tanpa pengaturan document root").

ini_set('display_errors', '0');

require __DIR__ . '/../src/bootstrap.php';

(new VanDamik\Api\App())->run();
