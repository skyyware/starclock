<?php
declare(strict_types=1);

foreach (['Schedule', 'Adapter', 'Store', 'SmtpTransport', 'Audience', 'Letter', 'MailPoetAdapter', 'QueueAdapter', 'DirectDelivery', 'Engine', 'Admin', 'Diagnostics', 'Plugin'] as $starclockClass) {
    require_once __DIR__ . '/' . $starclockClass . '.php';
}
unset($starclockClass);
