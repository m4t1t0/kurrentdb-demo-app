<?php

use App\Kernel;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    $appEnv = \is_string($context['APP_ENV'] ?? null) ? $context['APP_ENV'] : 'dev';

    return new Kernel($appEnv, \filter_var($context['APP_DEBUG'] ?? true, \FILTER_VALIDATE_BOOL));
};
