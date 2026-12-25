<?php
declare(strict_types=1);

// Redirect root requests to the Operations Room UI.
header('Location: ui/', true, 302);
exit;
