<?php
/**
 * Monitoreo de cambios externos (Excel/importadores): compara los productos
 * modificados desde la última revisión y envía solo las diferencias a Yuju.
 *
 * Lo invoca cron.php cuando corresponde por el intervalo configurado.
 * Ejecución puntual: php external_monitor.php --force
 */

if (!defined('_PS_VERSION_')) {
    $root_path = dirname(__FILE__);
    $candidates = [
        $root_path . '/../../config/config.inc.php',
        $root_path . '/../../../config/config.inc.php',
    ];
    $loaded = false;
    foreach ($candidates as $candidate) {
        if (file_exists($candidate)) {
            require_once $candidate;
            $init = dirname($candidate) . '/../init.php';
            $initAlt = dirname($candidate) . '/init.php';
            if (file_exists($initAlt)) {
                require_once $initAlt;
            } elseif (file_exists($init)) {
                require_once $init;
            }
            $loaded = true;
            break;
        }
    }
    if (!$loaded) {
        fwrite(STDERR, "No se pudo cargar PrestaShop\n");
        exit(1);
    }
}

require_once dirname(__FILE__) . '/../autoload.php';
require_once dirname(__FILE__) . '/../config/config.php';
require_once dirname(__FILE__) . '/../classes/YujuLogger.php';
require_once dirname(__FILE__) . '/../classes/YujuOAuth.php';
require_once dirname(__FILE__) . '/../classes/YujuApiClient.php';
require_once dirname(__FILE__) . '/../classes/YujuOfferAuditor.php';
require_once dirname(__FILE__) . '/../classes/YujuExternalChangeMonitor.php';

$is_web = (php_sapi_name() !== 'cli');

function yuju_monitor_log($message, $type = 'info', $is_web = false)
{
    if ($is_web) {
        echo '<p>' . htmlspecialchars('[' . strtoupper($type) . '] ' . $message) . '</p>';
    } else {
        echo '[' . strtoupper($type) . '] ' . $message . "\n";
    }
}

try {
    $force = false;
    if (class_exists('Tools') && Tools::getValue('force')) {
        $force = true;
    }
    if (isset($argv) && is_array($argv) && in_array('--force', $argv, true)) {
        $force = true;
    }

    if (!$force && !YujuExternalChangeMonitor::isMonitorDue()) {
        yuju_monitor_log('Monitoreo de cambios externos no corresponde por ahora (deshabilitado o intervalo no cumplido). Use --force para forzar.', 'info', $is_web);
        return;
    }

    $monitor = new YujuExternalChangeMonitor();
    $result = $monitor->runCheck($force);
    yuju_monitor_log($result['message'], !empty($result['success']) ? 'success' : 'error', $is_web);
} catch (Throwable $e) {
    yuju_monitor_log('Error: ' . $e->getMessage(), 'error', $is_web);
    (new YujuLogger())->error('external_monitor.php: ' . $e->getMessage());
}
