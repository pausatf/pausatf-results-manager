<?php
/** Simulate a temporary GD outage independently of the host PHP build. */
namespace PAUSATF\Results;

require_once __DIR__ . '/integration-settings.php';

function extension_loaded(string $name): bool {
    return $name === 'gd' ? ($GLOBALS['feature_gd'] ?? true) : \extension_loaded($name);
}
