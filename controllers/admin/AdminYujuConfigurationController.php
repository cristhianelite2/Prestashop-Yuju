<?php
/**
 * 2024 Yuju Integration.
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * @author    Yuju Integration Team
 * @copyright 2024 Yuju Integration
 * @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/../../classes/YujuOAuth.php';
require_once dirname(__FILE__) . '/../../classes/YujuApiClient.php';
require_once dirname(__FILE__) . '/../../classes/YujuLogger.php';
require_once dirname(__FILE__) . '/../../config/config.php';
require_once dirname(__FILE__) . '/../../classes/YujuOrderManager.php';

class AdminYujuConfigurationController extends ModuleAdminController
{
    /** @var string[] Intentos de detección del PHP CLI (para diagnóstico en el modal). */
    private $phpCliAttempts = [];

    /**
     * Emite una respuesta JSON y termina la petición AJAX.
     * PrestaShop 9 ya no expone ajaxDie() en este controlador.
     *
     * @param string $content JSON serializado
     */
    protected function yujuAjaxDie($content)
    {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }

        echo (string) $content;
        exit;
    }

    public function __construct()
    {
        $this->bootstrap = true;
        $this->table = 'yuju_oauth_tokens';
        $this->className = 'YujuOAuth';
        $this->identifier = 'id';
        $this->lang = false;
        $this->addRowAction('edit');
        $this->addRowAction('delete');

        parent::__construct();

        if ($this->module && method_exists($this->module, 'ensureYujuCategoryBulkTab')) {
            $this->module->ensureYujuCategoryBulkTab();
        }

        $this->meta_title = $this->trans('Yuju Configuration', array(), 'Modules.Yuju.Admin');
        $this->toolbar_title = $this->trans('Yuju Configuration', array(), 'Modules.Yuju.Admin');
    }

    public function setMedia($isNewTheme = false)
    {
        parent::setMedia($isNewTheme);

        if ($this->module) {
            $this->addCSS($this->module->getPathUri() . 'views/css/admin.css');
            // Romper la caché del navegador al cambiar admin.js, para evitar
            // que el backoffice siga mostrando el diagnóstico antiguo.
            $adminJsPath = dirname(__FILE__) . '/../../views/js/admin.js';
            $adminJsVersion = is_file($adminJsPath) ? (string) @filemtime($adminJsPath) : (string) time();
            $this->addJS($this->module->getPathUri() . 'views/js/admin.js?v=' . rawurlencode($adminJsVersion));
        }
    }

    public function initContent()
    {
        try {
            parent::initContent();

        // Vinculación con el monitor de telemetría: aquí solo se consulta el
        // estado (el registro ocurre tras una prueba de conectividad autorizada).
        YujuMonitor::ensureConnected();
        
        // Log para verificar que el controlador se carga
        file_put_contents(dirname(__FILE__) . '/../../logs/debug.log', 
            date('Y-m-d H:i:s') . " - AdminYujuConfigurationController initContent called\n", 
            FILE_APPEND | LOCK_EX);

        $oauth = new YujuOAuth();
        $api_client = new YujuApiClient();
        $logger = new YujuLogger();

        // Verificar si se está procesando el callback de OAuth
        if (Tools::getValue('code') && Tools::getValue('state')) {
            $this->processOAuthCallback($oauth);
        }

        // Obtener estado actual
        $oauth_status = $oauth->getOAuthStatus();
        $api_stats = $api_client->getApiStats();

        // Verificar estado del token y agregar alertas si es necesario
        $token_alerts = $this->checkTokenStatus($oauth);

        // Obtener datos de OAuth desde la base de datos
        $oauth_data = $oauth->getStoredTokenData();

        // Obtener configuración actual
        $config = [
            'YUJU_ENVIRONMENT' => YujuConfig::get('YUJU_ENVIRONMENT', 'production'),
            'YUJU_CLIENT_ID' => $oauth_data['client_id'] ?? YujuConfig::get('YUJU_CLIENT_ID'),
            'YUJU_CLIENT_SECRET' => $oauth_data['client_secret'] ?? YujuConfig::get('YUJU_CLIENT_SECRET'),
            'YUJU_REDIRECT_URI' => YujuConfig::get('YUJU_REDIRECT_URI'),
            'YUJU_AUTO_SYNC' => YujuConfig::get('YUJU_AUTO_SYNC', 1),
            'YUJU_SYNC_FREQUENCY' => YujuConfig::get('YUJU_SYNC_FREQUENCY', 3600),
            'YUJU_BATCH_SIZE' => YujuConfig::get('YUJU_BATCH_SIZE', 100),
            'YUJU_BATCH_FREQUENCY' => YujuConfig::get('YUJU_BATCH_FREQUENCY', 60),
            'YUJU_MAX_DAILY_SYNCS' => YujuConfig::get('YUJU_MAX_DAILY_SYNCS', 2),
            'YUJU_EMAIL_NOTIFICATIONS' => YujuConfig::notificationsEnabled() ? 1 : 0,
            'YUJU_NOTIFICATION_EMAIL' => YujuConfig::getNotificationEmail(),
            'YUJU_NOTIFY_TOKEN' => (int) YujuConfig::get('YUJU_NOTIFY_TOKEN', 1),
            'YUJU_NOTIFY_SYNC_SUMMARY' => (int) YujuConfig::get('YUJU_NOTIFY_SYNC_SUMMARY', 1),
            'YUJU_NOTIFY_CRON_ERRORS' => (int) YujuConfig::get('YUJU_NOTIFY_CRON_ERRORS', 1),
            'YUJU_NOTIFY_ORDER_STATUS' => (int) YujuConfig::get('YUJU_NOTIFY_ORDER_STATUS', 1),
            'YUJU_WEBHOOK_SECRET' => YujuConfig::get('YUJU_WEBHOOK_SECRET'),
            'YUJU_LOG_LEVEL' => YujuConfig::get('YUJU_LOG_LEVEL', 'info'),
            'YUJU_LOG_RETENTION' => YujuConfig::get('YUJU_LOG_RETENTION', 30),
            // Nuevas configuraciones que faltan
            'YUJU_PRESTASHOP_STORE_ID' => YujuConfig::get('YUJU_PRESTASHOP_STORE_ID', 1),
            'YUJU_STORE_LANGUAGE' => YujuConfig::get('YUJU_STORE_LANGUAGE', 'es'),
            'YUJU_SYNC_ENABLED' => YujuConfig::get('YUJU_SYNC_ENABLED', 1),
            'YUJU_SYNC_PRICES' => YujuConfig::get('YUJU_SYNC_PRICES', 1),
            'YUJU_SYNC_STOCK' => YujuConfig::get('YUJU_SYNC_STOCK', 1),
            'YUJU_SYNC_IMAGES' => YujuConfig::get('YUJU_SYNC_IMAGES', 1),
            'YUJU_SYNC_ORDERS' => YujuConfig::get('YUJU_SYNC_ORDERS', 1),
            'YUJU_ORDERS_SINCE_ENABLED' => YujuConfig::get('YUJU_ORDERS_SINCE_ENABLED', 1),
            'YUJU_ORDERS_SINCE_DATE' => YujuOrderManager::getOrdersSinceDate(),
            'YUJU_CLEAN_HTML' => YujuConfig::get('YUJU_CLEAN_HTML', 1),
            'YUJU_ENABLE_BULK_RESEND_PENDING' => YujuConfig::get('YUJU_ENABLE_BULK_RESEND_PENDING', 0),
            'YUJU_DB_TRIGGERS_ENABLED' => YujuConfig::get('YUJU_DB_TRIGGERS_ENABLED', 1),
            'YUJU_EXT_MONITOR_ENABLED' => YujuConfig::get('YUJU_EXT_MONITOR_ENABLED', 0),
            'YUJU_EXT_MONITOR_INTERVAL' => YujuConfig::get('YUJU_EXT_MONITOR_INTERVAL', 60),
            'YUJU_EXT_MONITOR_LAST_RUN_AT' => YujuConfig::get('YUJU_EXT_MONITOR_LAST_RUN_AT', ''),
            'YUJU_LOGGING_ENABLED' => YujuConfig::get('YUJU_LOGGING_ENABLED', 1),
            'YUJU_FORCE_UPDATE' => YujuConfig::get('YUJU_FORCE_UPDATE', 0),
            'YUJU_AUDIT_ENABLED' => YujuConfig::get('YUJU_AUDIT_ENABLED', 0),
            'YUJU_AUDIT_UI_ENABLED' => YujuConfig::get('YUJU_AUDIT_UI_ENABLED', 1),
            'YUJU_AUDIT_STOCK' => YujuConfig::get('YUJU_AUDIT_STOCK', 1),
            'YUJU_AUDIT_PRICE' => YujuConfig::get('YUJU_AUDIT_PRICE', 1),
            'YUJU_AUDIT_IMAGES' => YujuConfig::get('YUJU_AUDIT_IMAGES', 0),
            'YUJU_AUDIT_SCHEDULE' => YujuConfig::get('YUJU_AUDIT_SCHEDULE', 'daily'),
            'YUJU_AUDIT_TIMES_PER_PERIOD' => YujuConfig::get('YUJU_AUDIT_TIMES_PER_PERIOD', 1),
            'YUJU_AUDIT_LAST_RUN_AT' => YujuConfig::get('YUJU_AUDIT_LAST_RUN_AT', ''),
            'YUJU_GRAL_REPORT_ENABLED' => YujuConfig::get('YUJU_GRAL_REPORT_ENABLED', 0),
            'YUJU_GRAL_REPORT_MAX_DAILY' => YujuConfig::get('YUJU_GRAL_REPORT_MAX_DAILY', 2),
            'YUJU_GRAL_REPORT_ALLOW_RETRY' => YujuConfig::get('YUJU_GRAL_REPORT_ALLOW_RETRY', 0),
            'YUJU_GRAL_REPORT_WEEKDAYS' => YujuConfig::get('YUJU_GRAL_REPORT_WEEKDAYS', '1,2,3,4,5,6,7'),
            'YUJU_GRAL_REPORT_LAST_REQUEST_AT' => YujuConfig::get('YUJU_GRAL_REPORT_LAST_REQUEST_AT', ''),
            'YUJU_GRAL_REPORT_LAST_COMPLETED_AT' => YujuConfig::get('YUJU_GRAL_REPORT_LAST_COMPLETED_AT', ''),
        ];

        $gralWeekdaysRaw = (string) $config['YUJU_GRAL_REPORT_WEEKDAYS'];
        $gralWeekdaysSelected = [];
        $parsedDays = preg_split('/[\s,;]+/', $gralWeekdaysRaw, -1, PREG_SPLIT_NO_EMPTY);
        if (empty($parsedDays)) {
            $parsedDays = [1, 2, 3, 4, 5, 6, 7];
        }
        foreach ($parsedDays as $d) {
            $di = (int) $d;
            if ($di >= 1 && $di <= 7) {
                $gralWeekdaysSelected[$di] = true;
            }
        }

        // Generar URLs importantes para la configuración
        $link = new Link();
        $redirect_uri = $link->getModuleLink('yuju', 'oauth', [], true);
        $webhook_url = $link->getModuleLink('yuju', 'webhook', [], true);
        $terms_url = $link->getModuleLink('yuju', 'terms', [], true);
        $auth_url = $oauth_status['configured'] ? $oauth->getAuthorizationUrl() : null;
        $shop_base_url = rtrim($link->getPageLink('index', true), '/');
        $shop_name = Configuration::get('PS_SHOP_NAME');
        $shop_email = Configuration::get('PS_SHOP_EMAIL');
        
        // Forzar protocolo HTTPS en todas las URLs mostradas en el panel de configuración
        $redirect_uri = preg_replace('#^http://#i', 'https://', $redirect_uri);
        $webhook_url = preg_replace('#^http://#i', 'https://', $webhook_url);
        $terms_url = preg_replace('#^http://#i', 'https://', $terms_url);
        $shop_base_url = preg_replace('#^http://#i', 'https://', $shop_base_url);
        if (!empty($auth_url)) {
            $auth_url = preg_replace('#^http://#i', 'https://', $auth_url);
        }
        
        // URLs permitidas para autenticación (dominios donde se puede usar la app)
        $allowed_domains = [
            preg_replace('#^http://#i', 'https://', Tools::getHttpHost(true)),
            'https://' . ltrim(str_replace(['http://', 'https://'], '', Tools::getShopDomainSsl(true)), '/'),
        ];
        $allowed_domains = array_unique(array_filter($allowed_domains));

        $yuju_hooks_status = $this->getYujuHooksStatus();
        $yuju_hooks_all_active = true;
        foreach ($yuju_hooks_status as $h) {
            if (empty($h['registered'])) {
                $yuju_hooks_all_active = false;
                break;
            }
        }

        $yuju_tables_status = $this->getYujuTablesStatus();
        $yuju_tables_all_present = true;
        foreach ($yuju_tables_status as $t) {
            if (empty($t['exists'])) {
                $yuju_tables_all_present = false;
                break;
            }
        }

        if ($this->module && method_exists($this->module, 'ensureAuditTables')) {
            $this->module->ensureAuditTables();
        }
        if ($this->module && method_exists($this->module, 'ensureProductReportsTable')) {
            $this->module->ensureProductReportsTable();
        }
        if ($this->module && method_exists($this->module, 'ensureYujuAuditTabs')) {
            $this->module->ensureYujuAuditTabs();
        }

        require_once _PS_MODULE_DIR_ . 'yuju/classes/YujuProductGralReport.php';
        $gral_quota = YujuProductGralReport::getQuotaStatus();

        $audit_ui_link = $this->context->link->getAdminLink('AdminYujuAudit');
        $audit_monitoring_link = $this->context->link->getAdminLink('AdminYujuAuditMonitoring');

        $this->context->smarty->assign([
            'oauth_status' => $oauth_status,
            'api_stats' => $api_stats,
            'yuju_hooks_status' => $yuju_hooks_status,
            'yuju_hooks_all_active' => $yuju_hooks_all_active,
            'yuju_tables_status' => $yuju_tables_status,
            'yuju_tables_all_present' => $yuju_tables_all_present,
            'yuju_export_shops' => Shop::isFeatureActive() ? Shop::getShops(true) : [],
            'yuju_export_current_shop' => (int) $this->context->shop->id,
            'oauth_url' => $auth_url,
            'oauth_auth_url' => $auth_url,
            'module_path' => $this->module->getPathUri(),
            'current_tab' => 'configuration',
            // Use controller_name (AdminYujuConfiguration) instead of class name
            // (AdminYujuConfigurationController) for sidebar active states.
            'current_controller' => !empty($this->controller_name) ? $this->controller_name : get_class($this),
            'config' => $config,
            'current_index' => self::$currentIndex,
            'token' => Tools::getAdminTokenLite('AdminYujuConfiguration'),
            'ajax_url' => $this->context->link->getAdminLink('AdminYujuConfiguration'),
            'audit_ui_link' => $audit_ui_link,
            'audit_monitoring_link' => $audit_monitoring_link,
            'gral_quota' => $gral_quota,
            'gral_weekdays_selected' => $gralWeekdaysSelected,
            // Datos adicionales para el template
            'prestashop_shops' => Shop::getShops(true),
            'available_languages' => Language::getLanguages(false),
            // URLs importantes para mostrar en la configuración
            'yuju_urls' => [
                'terms_conditions' => $terms_url,
                'auth_url' => $auth_url,
                'redirect_uri' => $redirect_uri,
                'webhook_url' => $webhook_url,
                'allowed_domains' => $allowed_domains,
                'combined_domains' => (is_array($allowed_domains) ? implode(', ', $allowed_domains) : $allowed_domains) . (!empty($allowed_domains) ? ', ' : '') . $redirect_uri,
            ],
            'yuju_app_setup' => [
                'app_name' => 'Integracion Yuju - ' . (!empty($shop_name) ? $shop_name : 'PrestaShop'),
                'site_url' => $shop_base_url,
                'contact_email' => !empty($shop_email) ? $shop_email : '',
                'description' => 'Integracion oficial para sincronizar productos, stock, precios y ordenes entre PrestaShop y Yuju.',
                'terms_url' => $terms_url,
                // En esta integracion, la URL de autenticacion/callback coincide con el endpoint OAuth del modulo.
                'app_auth_url' => $redirect_uri,
                'allowed_redirection_urls' => (is_array($allowed_domains) ? implode(', ', $allowed_domains) : $allowed_domains) . (!empty($allowed_domains) ? ', ' : '') . $redirect_uri,
                'webhook_url' => $webhook_url,
            ],
        ]);

        // Verificar si es una petición AJAX
        if (Tools::getValue('ajax')) {
            $this->setTemplate('layout-ajax.tpl');
        } else {
            $this->setTemplate('configuration.tpl');
        }
        } catch (Throwable $e) {
            // Nunca dejar el panel en blanco cuando falle una consulta, una tabla o una dependencia.
            $message = 'No se pudo cargar la configuración de Yuju. Revisa los registros de PrestaShop para ver el detalle.';
            try {
                PrestaShopLogger::addLog(
                    '[Yuju] Error en AdminYujuConfigurationController::initContent: ' . $e->getMessage(),
                    3,
                    null,
                    'Module',
                    (int) ($this->module->id ?? 0),
                    true
                );
            } catch (Throwable $loggingError) {
                // El registro no debe impedir mostrar el error en pantalla.
            }
            $this->context->smarty->assign([
                'yuju_page_error' => $message,
                'yuju_page_error_detail' => (defined('_PS_MODE_DEV_') && _PS_MODE_DEV_)
                    ? $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'
                    : '',
            ]);
            $this->setTemplate('configuration_error.tpl');
        }
    }

    public function displayAjax()
    {
        file_put_contents(dirname(__FILE__) . '/../../logs/debug.log', 
            date('Y-m-d H:i:s') . " - displayAjax called\n", 
            FILE_APPEND | LOCK_EX);
    }
    
    /**
     * Procesa las peticiones AJAX para testProducts
     * 
     * NOTA: Usa cURL directo en lugar de YujuApiClient porque en el contexto
     * del controlador admin, YujuApiClient tiene problemas con el token.
     * Los tests externos (test_raw_curl.php, test_prestashop_context.php) 
     * funcionan correctamente, pero desde este controlador el token se hashea.
     * Solución: cURL directo con configuración exacta que funciona en Postman.
     */
    public function ajaxProcessTestProducts()
    {
        try {
            // Verificar el token antes de intentar crear producto
            $oauth = new YujuOAuth();
            $token = $oauth->getValidAccessToken();
            
            if (!$token) {
                throw new Exception("No hay token válido. Por favor reconecta OAuth.");
            }
            
            // Generar datos ficticios para producto de prueba
            $timestamp = time();
            $test_sku = 'TEST-YUJU-' . $timestamp;
            $test_product_name = 'Producto de Prueba Yuju ' . date('Y-m-d H:i:s');
            
            // Crear producto de prueba según la documentación de Yuju
            $product_data = [
                'sku_simple' => $test_sku,
                'sku' => $test_sku,
                'name' => $test_product_name,
                'description' => 'Este es un producto de prueba creado automáticamente para verificar la conexión con Yuju API.',
                'id_category' => 527,
                'stock' => 50,
                'price' => round(799.99, 2),
                'brand' => 'Samsung',
                'shipping' => 1,
                'dimensions_unit' => 'cm',
                'shipping_width' => round(7.31, 2),
                'shipping_depth' => round(0.79, 2),
                'shipping_height' => round(15.69, 2),
                'weight_unit' => 'kg',
                'weight' => round(0.169, 3),
                'images' => [],
                'listing_type' => 'gold_special',
                'ean' => '1234567890124',
                'product_weight' => '0.4',
                'net_content' => '300g',
                'channel_categories' => [],
                'channel_fields' => [
                    '15' => [
                        'custom' => [
                            'discount' => 20
                        ],
                        'general' => [
                            'name' => $test_product_name,
                            'price' => 800,
                            'stock' => 25
                        ]
                    ]
                ]
            ];
            
            // Preparar JSON con precisión correcta
            $old_precision = ini_get('serialize_precision');
            ini_set('serialize_precision', -1);
            $json_body = json_encode($product_data, JSON_UNESCAPED_SLASHES);
            ini_set('serialize_precision', $old_precision);
            
            // Enviar producto a Yuju usando cURL directo
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => 'https://api.tp.yuju.io/products',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => $json_body,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'Authorization: Bearer ' . $token
                ],
            ]);
            
            $response_body = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curl_error = curl_error($ch);
            curl_close($ch);
            
            $decoded_response = json_decode($response_body, true);
            $success = ($http_code >= 200 && $http_code < 300);
            
            $result = [
                'success' => $success,
                'http_code' => $http_code,
                'data' => $decoded_response,
                'error' => $success ? null : 'HTTP_' . $http_code,
                'message' => $success ? null : ($decoded_response['message'] ?? 'Error HTTP ' . $http_code),
            ];
            
            // Validar respuesta
            if (!$result['success']) {
                $this->yujuAjaxDie(json_encode([
                    'success' => false,
                    'message' => 'Error al crear producto de prueba',
                    'error' => $result['message'],
                    'http_code' => $result['http_code']
                ]));
            }
            
            // Un HTTP 2xx por sí solo no confirma el alta: Yuju debe devolver
            // al menos un producto en "success" y no reportar errores para el SKU de prueba.
            $created_products = (isset($result['data']['success']) && is_array($result['data']['success']))
                ? $result['data']['success']
                : [];
            $errors = (isset($result['data']['errors']) && is_array($result['data']['errors']))
                ? $result['data']['errors']
                : [];

            if (empty($created_products) || !empty($errors)) {
                $this->yujuAjaxDie(json_encode([
                    'success' => false,
                    'message' => !empty($errors)
                        ? 'Yuju reportó errores al crear el producto de prueba'
                        : 'Yuju respondió HTTP exitoso, pero no confirmó el producto en la lista "success".',
                    'http_code' => $result['http_code'],
                    'errors' => $errors,
                    'response' => $result['data'],
                ]));
            }

            $first_product = reset($created_products);
            
            $this->yujuAjaxDie(json_encode([
                'success' => true,
                'message' => '✅ Producto creado exitosamente en Yuju',
                'product' => [
                    'sku' => $first_product['sku'] ?? $test_sku,
                    'name' => $first_product['name'] ?? $test_product_name,
                    'id_product' => $first_product['id_product'] ?? null,
                    'id_shop' => $first_product['id_shop'] ?? null,
                ]
            ]));
            
        } catch (Exception $e) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'Error al procesar la prueba',
                'error' => $e->getMessage()
            ]));
        }
    }
    
    /**
     * Descarga un Excel con el formato de actualización de productos de Yuju.
     */
    private function exportProductsExcel()
    {
        require_once dirname(__FILE__) . '/../../classes/YujuProductExcelExporter.php';

        $idShop = (int) Tools::getValue('export_id_shop', (int) $this->context->shop->id);
        if ($idShop <= 0) {
            $idShop = (int) Configuration::get('PS_SHOP_DEFAULT');
        }

        if ($idShop !== (int) $this->context->shop->id && class_exists('Shop')) {
            // Que precios y stock se calculen para la tienda elegida.
            Shop::setContext(Shop::CONTEXT_SHOP, $idShop);
            $this->context->shop = new Shop($idShop);
        }

        try {
            $exporter = new YujuProductExcelExporter();
            $path = $exporter->build(
                (int) $this->context->language->id,
                $idShop,
                !Tools::getValue('include_inactive')
            );
        } catch (Exception $e) {
            $this->errors[] = 'No se pudo generar el Excel: ' . $e->getMessage();

            return;
        }

        if ($path === null) {
            $st = $exporter->stats;
            $this->errors[] = sprintf(
                'No hay productos para exportar en la tienda %d: %d producto(s) encontrado(s), %d sin SKU (referencia) omitido(s). '
                . 'Revisa la tienda seleccionada, marca "Incluir productos inactivos" o asigna referencias.',
                $idShop,
                (int) $st['products'],
                (int) $st['without_sku']
            );

            return;
        }

        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="yuju-productos-' . date('Ymd-His') . '.xlsx"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
        @unlink($path);
        exit;
    }

    public function postProcess()
    {
        if (Tools::isSubmit('exportProductsExcel')) {
            $this->exportProductsExcel();
        }

        if (Tools::isSubmit('submitOAuthConfig')) {
            $this->processOAuthConfiguration();
        } elseif (Tools::isSubmit('submitGeneralConfig')) {
            $this->processGeneralConfiguration();
        } elseif (Tools::isSubmit('submitConfiguration')) {
            $this->processMainConfiguration();
        } elseif (Tools::isSubmit('testConnection')) {
            $this->testApiConnection();
        } elseif (Tools::isSubmit('revokeToken')) {
            $this->revokeOAuthToken();
        }

        parent::postProcess();
    }

    /**
     * AJAX: solicita products-gral-report (máx. 2/día UTC).
     */
    public function ajaxProcessRequestGralReport()
    {
        try {
            if ($this->module && method_exists($this->module, 'ensureProductReportsTable')) {
                $this->module->ensureProductReportsTable();
            }
            require_once _PS_MODULE_DIR_ . 'yuju/classes/YujuProductGralReport.php';
            $service = new YujuProductGralReport();
            $result = $service->requestReport('manual', false);

            if (!empty($result['success']) && !empty($result['report_id']) && empty($result['already_running'])) {
                // Primer poll (async task; puede seguir processing)
                sleep(2);
                $poll = $service->pollAndDownload((int) $result['report_id']);
                $result['poll'] = $poll;
                if (!empty($poll['report'])) {
                    $result['report'] = $poll['report'];
                }
                if (!empty($poll['finished']) && !empty($poll['success'])) {
                    $result['message'] = $poll['message'];
                }
            }

            $result['quota'] = YujuProductGralReport::getQuotaStatus();
            exit(json_encode($result));
        } catch (Exception $e) {
            exit(json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ]));
        }
    }

    /**
     * Handle AJAX requests for testing API connection.
     */
    public function ajaxProcessTestConnection()
    {
        try {
            $api_client = new YujuApiClient();
            $result = $api_client->testConnection();

            $response = [
                'success' => true,
                'message' => $this->trans('Connection successful', array(), 'Modules.Yuju.Admin'),
                'data' => $result,
            ];
        } catch (Exception $e) {
            $response = [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }

        exit(json_encode($response));
    }

    /**
     * Handle AJAX requests for testing connectivity and getting stores.
     */
    public function ajaxProcessTestConnectivity()
    {
        try {
            $logger = new YujuLogger();
            $logger->info('Iniciando testConnectivity desde controlador', [
                'method' => 'ajaxProcessTestConnectivity',
                'timestamp' => date('Y-m-d H:i:s')
            ]);
            
            $oauth = new YujuOAuth();

            // El botón de conectividad no envía los secretos en el POST (por seguridad).
            // Por eso, si no vienen en la petición, usar las credenciales ya guardadas.
            // No registrar ni devolver nunca los valores de las credenciales.
            $oauth_data_debug = $oauth->getStoredTokenData();
            $raw_client_id = trim((string) Tools::getValue('YUJU_CLIENT_ID', ''));
            $raw_client_secret = trim((string) Tools::getValue('YUJU_CLIENT_SECRET', ''));

            if ($raw_client_id === '') {
                $raw_client_id = trim((string) ($oauth_data_debug['client_id'] ?? YujuConfig::get('YUJU_CLIENT_ID', '')));
            }
            if ($raw_client_secret === '') {
                $raw_client_secret = trim((string) ($oauth_data_debug['client_secret'] ?? YujuConfig::get('YUJU_CLIENT_SECRET', '')));
            }

            $has_form_client_id = ($raw_client_id !== '');
            $has_form_client_secret = ($raw_client_secret !== '');
            $credentials_ready = $has_form_client_id && $has_form_client_secret;

            if (!$credentials_ready) {
                $debug = [
                    'credentials' => [
                        'has_client_id' => $has_form_client_id,
                        'has_client_secret' => $has_form_client_secret,
                        'client_id_length' => strlen($raw_client_id),
                        'client_secret_length' => strlen($raw_client_secret),
                    ],
                    'db_oauth_snapshot' => [
                        'has_client_id' => !empty($oauth_data_debug['client_id']),
                        'has_client_secret' => !empty($oauth_data_debug['client_secret']),
                        'client_id_length' => !empty($oauth_data_debug['client_id']) ? strlen($oauth_data_debug['client_id']) : 0,
                        'client_secret_length' => !empty($oauth_data_debug['client_secret']) ? strlen($oauth_data_debug['client_secret']) : 0,
                    ],
                    'hint' => 'Guarda ID de Cliente y Secreto de Cliente antes de probar conectividad.',
                ];

                $response = [
                    'success' => false,
                    'message' => 'Faltan credenciales OAuth: completa ID de Cliente y Secreto de Cliente.',
                    'debug' => $debug,
                ];

                $logger->warning('testConnectivity sin credenciales completas', $debug);
                exit(json_encode($response));
            }
            
            // Verificar el estado de OAuth antes de obtener el token
            $oauth_status = $oauth->getOAuthStatus();
            $logger->info('Estado de OAuth verificado', [
                'oauth_status' => $oauth_status
            ]);
            
            // Obtener el access token
            $access_token = $oauth->getValidAccessToken();
            
            $logger->info('Resultado de getValidAccessToken', [
                'has_access_token' => !empty($access_token),
                'token_length' => $access_token ? strlen($access_token) : 0,
                'token_prefix' => $access_token ? substr($access_token, 0, 10) . '...' : 'null'
            ]);
            
            if (!$access_token) {
                $logger->error('No se pudo obtener token de acceso válido', [
                    'oauth_configured' => $oauth_status['configured'] ?? false,
                    'has_token' => $oauth_status['has_token'] ?? false,
                    'token_valid' => $oauth_status['token_valid'] ?? false
                ]);
                throw new Exception('No hay token de acceso válido. Por favor, autoriza la conexión OAuth primero.');
            }
            
            // Probar conectividad obteniendo lista de suscripciones activas
            // Según documentación: GET https://api.tp.yuju.io/webhook-sub
            $endpoint = 'https://api.tp.yuju.io/webhook-sub';
            $logger->info('Realizando petición GET al endpoint', ['endpoint' => $endpoint]);
            
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $endpoint,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => [
                    'Authorization: ' . $access_token,
                    'Accept: application/json',
                    'Content-Type: application/json'
                ],
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            
            $api_response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curl_error = curl_error($ch);
            curl_close($ch);
            
            if ($curl_error) {
                throw new Exception('Error cURL: ' . $curl_error);
            }

            // Vinculación autorizada con el monitor de telemetría (best-effort):
            // solo se registra la tienda si la prueba de conectividad fue correcta.
            try {
                $connection_ok = ($http_code >= 200 && $http_code < 300);

                YujuMonitor::attemptRegistration([
                    'success' => $connection_ok,
                    'state' => $connection_ok ? 'connected' : 'error',
                    'needs_auth' => ($http_code === 401 || $http_code === 403),
                ], true);
            } catch (Throwable $e) {
                // Best-effort: un monitor caído no interrumpe la configuración.
            }
            
            $logger->info('Respuesta de la API recibida', [
                'http_code' => $http_code,
                'response_length' => strlen($api_response),
                'response_preview' => substr($api_response, 0, 100)
            ]);
            
            // Obtener datos del token para debug
            $oauth_data = $oauth->getStoredTokenData();
            
            // Preparar respuesta exitosa
            $response = [
                'success' => true,
                'message' => 'Conectividad probada exitosamente',
                'data' => [
                    'endpoint' => $endpoint,
                    'http_code' => $http_code,
                    'response' => $api_response,
                    'status_text' => $this->getHttpStatusText($http_code),
                    'token_debug' => [
                        'token_usado' => $access_token,
                        'token_length' => strlen($access_token),
                        'token_db' => $oauth_data['access_token'] ?? 'N/A',
                        'son_iguales' => ($access_token === ($oauth_data['access_token'] ?? '')),
                        'expires_at' => $oauth_data['token_expires'] ?? 'N/A',
                        'client_id' => $oauth_data['client_id'] ?? 'N/A'
                    ]
                ],
            ];
            
            $logger->info('testConnectivity completado exitosamente', [
                'endpoint' => $endpoint,
                'http_code' => $http_code
            ]);
            
        } catch (Exception $e) {
            $logger = new YujuLogger();
            $logger->error('Error en testConnectivity', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            $response = [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }

        exit(json_encode($response));
    }
    
    /**
     * Get HTTP status text for a given status code
     */
    private function getHttpStatusText($code)
    {
        $status_codes = [
            200 => 'OK',
            201 => 'Created',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            500 => 'Internal Server Error',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable'
        ];
        
        return $status_codes[$code] ?? 'Unknown Status';
    }

    /**
     * Handle AJAX requests for OAuth status.
     */
    public function ajaxProcessGetOAuthStatus()
    {
        try {
            $oauth = new YujuOAuth();
            $status = $oauth->getOAuthStatus();

            $response = [
                'success' => true,
                'data' => $status,
            ];
        } catch (Exception $e) {
            $response = [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }

        exit(json_encode($response));
    }

    /**
     * AJAX: publica el endpoint protegido fuera de /modules si todavía no existe.
     * Nunca sobrescribe un archivo ya instalado en la raíz de la tienda.
     */
    public function ajaxProcessInstallExternalCronTrigger()
    {
        @set_time_limit(90);
        $shopRoot = defined('_PS_ROOT_DIR_') ? _PS_ROOT_DIR_ : dirname(rtrim(_PS_MODULE_DIR_, '/\\'));
        $targetDir = rtrim($shopRoot, '/\\') . DIRECTORY_SEPARATOR . 'yuju' . DIRECTORY_SEPARATOR;
        $sources = [
            'oauth.php' => 'deployment/root/yuju/oauth.php',
            'terms.php' => 'deployment/root/yuju/terms.php',
            'trigger.php' => 'yuju/trigger.php',
            'webhook.php' => 'deployment/root/yuju/webhook.php',
        ];

        if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            $this->yujuAjaxDie(json_encode(['success' => false, 'message' => 'No se pudo crear ' . $targetDir . '. Verifica permisos.']));
        }
        if (!is_writable($targetDir)) {
            $this->yujuAjaxDie(json_encode(['success' => false, 'message' => 'La carpeta ' . $targetDir . ' no tiene permisos de escritura.']));
        }

        $copied = [];
        $errors = [];
        foreach ($sources as $fileName => $relativePath) {
            $url = 'https://raw.githubusercontent.com/cristhianelite2/Prestashop-Yuju/main/' . $relativePath;
            $content = false;
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 3,
                    CURLOPT_CONNECTTIMEOUT => 8,
                    CURLOPT_TIMEOUT => 20,
                    CURLOPT_USERAGENT => 'PrestaShop-Yuju-Endpoint-Installer',
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                $body = curl_exec($ch);
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                curl_close($ch);
                if ($body !== false && $httpCode >= 200 && $httpCode < 300) {
                    $content = $body;
                } else {
                    $errors[] = $fileName . ': descarga desde GitHub falló' . ($httpCode ? ' (HTTP ' . $httpCode . ')' : '') . ($curlError ? ' - ' . $curlError : '');
                }
            } else {
                $context = stream_context_create([
                    'http' => ['timeout' => 20, 'header' => "User-Agent: PrestaShop-Yuju-Endpoint-Installer\r\n"],
                    'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
                ]);
                $body = @file_get_contents($url, false, $context);
                if ($body !== false && $body !== '') {
                    $content = $body;
                } else {
                    $errors[] = $fileName . ': no se pudo descargar desde GitHub (cURL no está disponible).';
                }
            }

            if (!is_string($content) || trim($content) === '' || strpos($content, '<?php') === false) {
                if (is_string($content)) {
                    $errors[] = $fileName . ': GitHub devolvió contenido vacío o inválido.';
                }
                continue;
            }

            $temp = $targetDir . '.' . $fileName . '.yuju-tmp-' . bin2hex(random_bytes(5));
            if (@file_put_contents($temp, $content, LOCK_EX) === false) {
                $errors[] = $fileName . ': no se pudo escribir el archivo temporal.';
                continue;
            }
            @chmod($temp, 0644);
            if (!@rename($temp, $targetDir . $fileName)) {
                @unlink($temp);
                $errors[] = $fileName . ': no se pudo reemplazar el archivo de destino.';
                continue;
            }
            $copied[] = $fileName;
        }

        clearstatcache();
        $verified = [];
        foreach (array_keys($sources) as $fileName) {
            if (is_file($targetDir . $fileName) && is_readable($targetDir . $fileName) && filesize($targetDir . $fileName) > 0) {
                $verified[] = $fileName;
            } else {
                $errors[] = $fileName . ': no existe o está vacío después de copiar.';
            }
        }
        $success = count($verified) === 4 && empty($errors);
        $message = $success
            ? 'Instalados y verificados los 4 endpoints: ' . implode(', ', $verified) . '.'
            : 'Verificados ' . count($verified) . ' de 4 endpoints. ' . implode(' ', array_unique($errors));
        $this->yujuAjaxDie(json_encode([
            'success' => $success,
            'copied_files' => $copied,
            'verified_files' => $verified,
            'errors' => array_values(array_unique($errors)),
            'message' => $message,
            'path' => $targetDir,
        ]));
    }

    /**
     * AJAX: listado de scripts cron y última ejecución registrada.
     */
    public function ajaxProcessGetCronManagerData()
    {
        $scripts = $this->getCronScriptsCatalog();
        $runs = $this->readCronRunsRegistry();

        $rows = [];
        foreach ($scripts as $script) {
            $key = $script['file'];
            $last = isset($runs[$key]) && is_array($runs[$key]) ? $runs[$key] : null;
            $rows[] = [
                'file' => $script['file'],
                'label' => $script['label'],
                'description' => $script['description'],
                'required_mode' => isset($script['required_mode']) ? $script['required_mode'] : 'manual',
                'last_run_at' => $last && !empty($last['ran_at']) ? $last['ran_at'] : null,
                'last_status' => $last && !empty($last['status']) ? $last['status'] : null,
                'last_duration_ms' => $last && isset($last['duration_ms']) ? (int) $last['duration_ms'] : null,
            ];
        }

        $this->yujuAjaxDie(json_encode([
            'success' => true,
            'crons' => $rows,
        ]));
    }

    /**
     * AJAX: devuelve URLs protegidas para programadores externos de tareas web.
     * Cada script tiene un token aleatorio e independiente.
     */
    public function ajaxProcessGetCronUrlTasks()
    {
        $regenerate = (bool) Tools::getValue('regenerate', false);
        $scripts = [
            'cron.php' => [
                'label' => 'Tareas generales',
                'description' => 'Sincronización y tareas generales programadas. Frecuencia sugerida: cada 5 minutos.',
            ],
            'process_queue.php' => [
                'label' => 'Cola de sincronización',
                'description' => 'Procesa cambios pendientes de productos. Frecuencia sugerida: cada 2 minutos.',
            ],
        ];

        $tokens = YujuConfig::get('YUJU_CRON_URL_TOKENS', []);
        if (is_string($tokens)) {
            $decoded = json_decode($tokens, true);
            $tokens = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($tokens)) {
            $tokens = [];
        }

        $changed = false;
        foreach ($scripts as $script => $metadata) {
            if ($regenerate || empty($tokens[$script]) || !preg_match('/^[a-f0-9]{64}$/', (string) $tokens[$script])) {
                try {
                    $tokens[$script] = bin2hex(random_bytes(32));
                } catch (Exception $e) {
                    $this->yujuAjaxDie(json_encode([
                        'success' => false,
                        'message' => 'No se pudieron generar los tokens seguros para las URLs.',
                    ]));
                }
                $changed = true;
            }
        }

        if ($changed && !YujuConfig::set(
            'YUJU_CRON_URL_TOKENS',
            json_encode($tokens),
            'string',
            'Tokens individuales para URLs protegidas de tareas programadas Yuju'
        )) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'No se pudieron guardar los tokens. Comprueba que la tabla de configuración de Yuju esté disponible.',
            ]));
        }

        $baseUrl = Tools::getShopDomainSsl(true) . __PS_BASE_URI__ . 'yuju/trigger.php';
        $rows = [];
        foreach ($scripts as $script => $metadata) {
            $rows[] = [
                'script' => $script,
                'label' => $metadata['label'],
                'description' => $metadata['description'],
                'url' => $baseUrl . '?task=' . rawurlencode($script) . '&token=' . rawurlencode($tokens[$script]),
            ];
        }

        $this->yujuAjaxDie(json_encode([
            'success' => true,
            'regenerated' => $regenerate,
            'tasks' => $rows,
            'message' => $regenerate
                ? 'Se regeneraron los tokens. Las URLs anteriores dejaron de funcionar.'
                : 'URLs protegidas listas. Guárdalas únicamente en tu programador externo.',
        ]));
    }

    /**
     * AJAX: lanza un cron en segundo plano (no bloquea la sesión del BO).
     */
    public function ajaxProcessRunCronScript()
    {
        // Liberar lock de sesión YA: otras pestañas del admin pueden seguir navegando.
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }

        $script = trim((string) Tools::getValue('script', ''));
        $catalog = $this->getCronScriptsCatalog();
        $allowed = [];
        foreach ($catalog as $c) {
            $allowed[$c['file']] = $c;
        }

        if ($script === '' || !isset($allowed[$script])) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'Cron no válido.',
            ]));
        }

        $path = dirname(__FILE__) . '/../../cron/' . $script;
        if (!is_file($path)) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'Archivo de cron no encontrado.',
            ]));
        }

        $phpBin = $this->resolvePhpCliBinary();
        if (!$phpBin) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'No se encontró un binario PHP CLI válido para ejecutar crons.'
                    . "\n" . $this->getPhpCliDiagnostics(),
            ]));
        }

        require_once dirname(__FILE__) . '/../../classes/YujuCronJobRunner.php';
        $runner = new YujuCronJobRunner();
        $started = $runner->start($script, $phpBin);

        if (empty($started['success'])) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'async' => true,
                'job_id' => isset($started['job_id']) ? $started['job_id'] : null,
                'message' => isset($started['message']) ? $started['message'] : 'No se pudo iniciar el cron en background.',
            ]));
        }

        $this->yujuAjaxDie(json_encode([
            'success' => true,
            'async' => true,
            'job_id' => $started['job_id'],
            'script' => $script,
            'message' => $started['message'],
        ]));
    }

    /**
     * AJAX: estado/salida de un job de cron en background.
     */
    public function ajaxProcessGetCronJobStatus()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }

        $jobId = trim((string) Tools::getValue('job_id', ''));
        require_once dirname(__FILE__) . '/../../classes/YujuCronJobRunner.php';
        $runner = new YujuCronJobRunner();
        $job = $runner->getJob($jobId);

        if (!$job) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'Job no encontrado.',
            ]));
        }

        $status = isset($job['status']) ? (string) $job['status'] : '';
        $done = in_array($status, ['success', 'error'], true);

        // Nunca devolver un job terminado sin un diagnóstico visible. Esto también
        // permite entender jobs antiguos cuyo JSON quedó guardado sin el campo output.
        $output = isset($job['output']) ? trim((string) $job['output']) : '';
        if ($done && $output === '') {
            $details = [
                '=== DIAGNÓSTICO DEL JOB ===',
                'Job: ' . (isset($job['id']) ? $job['id'] : $jobId),
                'Script: ' . (isset($job['script']) ? $job['script'] : '(desconocido)'),
                'Estado final: ' . ($status !== '' ? $status : '(desconocido)'),
                'Inicio: ' . (!empty($job['started_at']) ? $job['started_at'] : '(no registrado)'),
                'Fin: ' . (!empty($job['finished_at']) ? $job['finished_at'] : '(no registrado)'),
                'Código de salida: ' . (isset($job['exit_code']) && $job['exit_code'] !== null ? $job['exit_code'] : '(no registrado)'),
                'Duración: ' . (isset($job['duration_ms']) && $job['duration_ms'] !== null ? $job['duration_ms'] . ' ms' : '(no registrada)'),
                '',
                'ERROR DE DIAGNÓSTICO: el job terminó, pero el archivo persistido no contiene salida stdout/stderr.',
                'No es posible reconstruir la salida original de este job. Este resultado no confirma que el cron haya realizado cambios.',
                'Revise permisos de escritura de cache/cron_jobs y confirme que cron/run_cron_job.php y classes/YujuCronJobRunner.php estén actualizados en el servidor.',
            ];
            $output = implode("\n", $details);
        }

        $this->yujuAjaxDie(json_encode([
            'success' => true,
            'done' => $done,
            'job' => [
                'id' => isset($job['id']) ? $job['id'] : $jobId,
                'script' => isset($job['script']) ? $job['script'] : '',
                'status' => $status,
                'message' => isset($job['message']) ? $job['message'] : '',
                'created_at' => isset($job['created_at']) ? $job['created_at'] : null,
                'started_at' => isset($job['started_at']) ? $job['started_at'] : null,
                'finished_at' => isset($job['finished_at']) ? $job['finished_at'] : null,
                'exit_code' => isset($job['exit_code']) ? $job['exit_code'] : null,
                'duration_ms' => isset($job['duration_ms']) ? $job['duration_ms'] : null,
                'output' => $output,
            ],
        ]));
    }

    /**
     * Obtiene un ejecutable PHP CLI válido (evita php-fpm).
     *
     * @return string|null
     */
    private function resolvePhpCliBinary()
    {
        $this->phpCliAttempts = [];

        // Sin exec/proc_open/popen PHP no puede lanzar procesos: ningún binario serviría.
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (count(array_intersect(['exec', 'proc_open', 'popen'], $disabled)) === 3) {
            $this->phpCliAttempts[] = 'exec, proc_open y popen están en disable_functions: '
                . 'el servidor no permite lanzar procesos desde PHP. Usa solo crontab.';

            return null;
        }

        $ver = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $candidates = [];

        // 1) Ruta fijada manualmente (prioridad máxima).
        $custom = trim((string) YujuConfig::get('YUJU_PHP_CLI_PATH', ''));
        if ($custom !== '') {
            $candidates[] = $custom;
        }

        // 2) PHP actual y derivados: bajo php-fpm, "php" / "phpX.Y" suelen estar en el mismo directorio.
        if (defined('PHP_BINARY') && PHP_BINARY) {
            $candidates[] = PHP_BINARY;
        }
        $dirs = [];
        if (defined('PHP_BINARY') && PHP_BINARY) {
            $dirs[] = dirname(PHP_BINARY);
        }
        if (defined('PHP_BINDIR') && PHP_BINDIR) {
            $dirs[] = PHP_BINDIR;
        }
        foreach (array_unique($dirs) as $dir) {
            $candidates[] = $dir . '/php';
            $candidates[] = $dir . '/php' . $ver;
        }

        // 3) Nombres en PATH y rutas habituales.
        $candidates = array_merge($candidates, [
            'php' . $ver,
            'php',
            'php8.4',
            'php8.3',
            'php8.2',
            'php8.1',
            '/usr/bin/php',
            '/usr/local/bin/php',
            // cPanel EasyApache (EA-PHP).
            '/opt/cpanel/ea-php84/root/usr/bin/php',
            '/opt/cpanel/ea-php83/root/usr/bin/php',
            '/opt/cpanel/ea-php82/root/usr/bin/php',
            '/opt/cpanel/ea-php81/root/usr/bin/php',
            // CloudLinux alt-php.
            '/opt/alt/php84/usr/bin/php',
            '/opt/alt/php83/usr/bin/php',
            '/opt/alt/php82/usr/bin/php',
            '/opt/alt/php81/usr/bin/php',
            '/opt/cloudlinux/alt-php84/root/usr/bin/php',
            '/opt/cloudlinux/alt-php83/root/usr/bin/php',
            '/opt/cloudlinux/alt-php82/root/usr/bin/php',
            '/opt/cloudlinux/alt-php81/root/usr/bin/php',
        ]);

        // 4) Plesk, Remi y similares (versión variable).
        foreach (['/opt/plesk/php/*/bin/php', '/opt/remi/php*/root/usr/bin/php', '/usr/local/php*/bin/php'] as $pattern) {
            $found = @glob($pattern);
            if (is_array($found)) {
                $candidates = array_merge($candidates, $found);
            }
        }

        $checked = [];
        foreach ($candidates as $bin) {
            $bin = trim((string) $bin);
            if ($bin === '' || isset($checked[$bin])) {
                continue;
            }
            $checked[$bin] = true;

            $sapi = $this->detectPhpSapi($bin);
            if ($sapi === 'cli') {
                return $bin;
            }
            // No filtrar con is_file()/is_executable(): open_basedir los bloquea aunque exec() sí funcione.
            $this->phpCliAttempts[] = $bin . ' → ' . ($sapi !== '' ? $sapi : 'sin respuesta');
        }

        return null;
    }

    /**
     * Texto de diagnóstico cuando no se encuentra PHP CLI.
     *
     * @return string
     */
    private function getPhpCliDiagnostics()
    {
        $disabled = trim((string) ini_get('disable_functions'));

        return implode("\n", array_merge([
            'PHP_SAPI (web): ' . PHP_SAPI,
            'PHP_BINARY: ' . (PHP_BINARY ? PHP_BINARY : '(vacío)'),
            'PHP_BINDIR: ' . (defined('PHP_BINDIR') ? PHP_BINDIR : '(n/d)'),
            'disable_functions: ' . ($disabled !== '' ? $disabled : '(ninguna)'),
            'Disponibilidad de funciones: exec=' . (function_exists('exec') ? 'sí' : 'no')
                . ', proc_open=' . (function_exists('proc_open') ? 'sí' : 'no')
                . ', popen=' . (function_exists('popen') ? 'sí' : 'no'),
            'Candidatos probados:',
        ], $this->phpCliAttempts));
    }

    private function detectPhpSapi($bin)
    {
        $cmd = escapeshellarg($bin) . " -n -r 'echo PHP_SAPI;' 2>&1";
        $lastOutput = '';
        $lastCode = null;
        $launchMethods = [];

        // No invocar funciones deshabilitadas: PHP 8 puede eliminarlas de function_exists().
        if (function_exists('exec')) {
            $launchMethods[] = 'exec';
            $out = [];
            $code = 1;
            @exec($cmd, $out, $code);
            $lastOutput = trim(implode("\n", $out));
            $lastCode = $code;
            if ($code === 0 && $lastOutput !== '') {
                return strtolower($lastOutput);
            }
        }

        if (function_exists('proc_open')) {
            $launchMethods[] = 'proc_open';
            $pipes = [];
            $process = @proc_open($cmd, [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);
            if (is_resource($process)) {
                if (isset($pipes[0]) && is_resource($pipes[0])) {
                    fclose($pipes[0]);
                }
                $stdout = isset($pipes[1]) && is_resource($pipes[1]) ? stream_get_contents($pipes[1]) : '';
                $stderr = isset($pipes[2]) && is_resource($pipes[2]) ? stream_get_contents($pipes[2]) : '';
                if (isset($pipes[1]) && is_resource($pipes[1])) {
                    fclose($pipes[1]);
                }
                if (isset($pipes[2]) && is_resource($pipes[2])) {
                    fclose($pipes[2]);
                }
                $code = @proc_close($process);
                $lastOutput = trim((string) $stdout . "\n" . (string) $stderr);
                $lastCode = $code;
                if ($code === 0 && trim((string) $stdout) !== '') {
                    return strtolower(trim((string) $stdout));
                }
            } else {
                $lastOutput = 'proc_open no pudo crear el proceso';
            }
        }

        if (function_exists('popen')) {
            $launchMethods[] = 'popen';
            $handle = @popen($cmd, 'r');
            if (is_resource($handle)) {
                $output = stream_get_contents($handle);
                $code = @pclose($handle);
                $lastOutput = trim((string) $output);
                $lastCode = $code;
                if ($code === 0 && $lastOutput !== '') {
                    return strtolower($lastOutput);
                }
            } else {
                $lastOutput = 'popen no pudo crear el proceso';
            }
        }

        if (!$launchMethods) {
            return 'sin respuesta (exec/proc_open/popen no disponibles)';
        }

        $detail = $lastOutput !== '' ? $lastOutput : 'sin salida del proceso';
        $codeText = $lastCode !== null ? '; código=' . $lastCode : '';
        return 'error' . $codeText . ': ' . $detail;
    }

    /**
     * Procesa la configuración OAuth.
     */
    private function processOAuthConfiguration()
    {
        $client_id = Tools::getValue('client_id');
        $client_secret = Tools::getValue('client_secret');
        $environment = Tools::getValue('environment');

        if (empty($client_id) || empty($client_secret)) {
            $this->errors[] = $this->trans('Client ID y Client Secret son requeridos', array(), 'Modules.Yuju.Admin');

            return;
        }

        try {
            YujuConfig::set('YUJU_API_CLIENT_ID', $client_id, 'string');
            YujuConfig::set('YUJU_API_CLIENT_SECRET', $client_secret, 'string');
            YujuConfig::set('YUJU_API_ENVIRONMENT', $environment, 'string');

            $oauth = new YujuOAuth();
            $oauth->updateCredentials($client_id, $client_secret);

            $this->confirmations[] = $this->trans('Configuración OAuth guardada correctamente', array(), 'Modules.Yuju.Admin');

            $logger = new YujuLogger();
            $logger->info('Configuración OAuth actualizada', [
                'environment' => $environment,
                'client_id' => substr($client_id, 0, 8) . '...',
            ]);
        } catch (Exception $e) {
            $this->errors[] = $this->trans('Error al guardar configuración: ', array(), 'Modules.Yuju.Admin') . $e->getMessage();
        }
    }

    /**
     * Procesa la configuración general.
     */
    private function processGeneralConfiguration()
    {
        $configs = [
            'YUJU_BATCH_SIZE' => (int) Tools::getValue('batch_size'),
            'YUJU_BATCH_FREQUENCY' => (int) Tools::getValue('batch_frequency'),
            'YUJU_MAX_DAILY_SYNCS' => (int) Tools::getValue('max_daily_syncs'),
            'YUJU_AUDIT_FREQUENCY' => (int) Tools::getValue('audit_frequency'),
            'YUJU_EMAIL_NOTIFICATIONS' => (int) Tools::getValue('email_notifications'),
            'YUJU_NOTIFICATION_EMAIL' => Tools::getValue('notification_email'),
            'YUJU_ERROR_THRESHOLD' => (int) Tools::getValue('error_threshold'),
        ];

        // Validaciones
        if ($configs['YUJU_BATCH_SIZE'] < 1 || $configs['YUJU_BATCH_SIZE'] > 500) {
            $this->errors[] = $this->trans('El tamaño del lote debe estar entre 1 y 500', array(), 'Modules.Yuju.Admin');

            return;
        }

        if ($configs['YUJU_BATCH_FREQUENCY'] < 30 || $configs['YUJU_BATCH_FREQUENCY'] > 3600) {
            $this->errors[] = $this->trans('La frecuencia debe estar entre 30 y 3600 segundos', array(), 'Modules.Yuju.Admin');

            return;
        }
        
        if ($configs['YUJU_MAX_DAILY_SYNCS'] < 1 || $configs['YUJU_MAX_DAILY_SYNCS'] > 2) {
            $this->errors[] = $this->trans('El máximo de actualizaciones diarias debe ser 1 o 2 (límite API Yuju)', array(), 'Modules.Yuju.Admin');

            return;
        }

        if ($configs['YUJU_EMAIL_NOTIFICATIONS'] && empty($configs['YUJU_NOTIFICATION_EMAIL'])) {
            $this->errors[] = $this->trans('Email de notificación es requerido si las notificaciones están habilitadas', array(), 'Modules.Yuju.Admin');

            return;
        }

        try {
            foreach ($configs as $key => $value) {
                YujuConfig::set($key, $value, 'string');
            }

            $this->confirmations[] = $this->trans('Configuración general guardada correctamente', array(), 'Modules.Yuju.Admin');

            $logger = new YujuLogger();
            $logger->info('Configuración general actualizada', $configs);
        } catch (Exception $e) {
            $this->errors[] = $this->trans('Error al guardar configuración: ', array(), 'Modules.Yuju.Admin') . $e->getMessage();
        }
    }

    /**
     * Procesa el callback de OAuth.
     */
    private function processOAuthCallback($oauth)
    {
        $code = Tools::getValue('code');
        $state = Tools::getValue('state');
        $error = Tools::getValue('error');

        if ($error) {
            $this->errors[] = $this->trans('Error en OAuth: ', array(), 'Modules.Yuju.Admin') . $error;

            return;
        }

        try {
            $oauth->exchangeCodeForToken($code, $state);
            $this->confirmations[] = $this->trans('Autenticación OAuth completada exitosamente', array(), 'Modules.Yuju.Admin');

            // Redireccionar para limpiar la URL
            Tools::redirectAdmin($this->context->link->getAdminLink('AdminYujuConfiguration'));
        } catch (Exception $e) {
            $this->errors[] = $this->trans('Error en autenticación OAuth: ', array(), 'Modules.Yuju.Admin') . $e->getMessage();
        }
    }

    /**
     * Prueba la conexión con la API.
     */
    private function testApiConnection()
    {
        try {
            $api_client = new YujuApiClient();

            if (!$api_client->isApiAvailable()) {
                $this->errors[] = $this->trans('No se pudo conectar con la API de Yuju', array(), 'Modules.Yuju.Admin');

                return;
            }

            $user_info = $api_client->getUserInfo();

            if ($user_info['success']) {
                $this->confirmations[] = $this->trans('Conexión exitosa con la API de Yuju', array(), 'Modules.Yuju.Admin');

                $logger = new YujuLogger();
                $logger->info('Prueba de conexión API exitosa', [
                    'user_data' => $user_info['data'],
                ]);
            } else {
                $this->errors[] = $this->trans('Error en la conexión: ', array(), 'Modules.Yuju.Admin') . $user_info['message'];
            }
        } catch (Exception $e) {
            $this->errors[] = $this->trans('Error al probar conexión: ', array(), 'Modules.Yuju.Admin') . $e->getMessage();
        }
    }

    /**
     * Revoca el token OAuth.
     */
    private function revokeOAuthToken()
    {
        try {
            $oauth = new YujuOAuth();
            $oauth->revokeToken();

            $this->confirmations[] = $this->trans('Token OAuth revocado correctamente', array(), 'Modules.Yuju.Admin');

            $logger = new YujuLogger();
            $logger->info('Token OAuth revocado');
        } catch (Exception $e) {
            $this->errors[] = $this->trans('Error al revocar token: ', array(), 'Modules.Yuju.Admin') . $e->getMessage();
        }
    }

    /**
     * Renderiza el formulario de configuración OAuth.
     */
    public function renderOAuthForm()
    {
        $fields_form = [
            'form' => [
                'legend' => [
                    'title' => $this->trans('Configuración OAuth', array(), 'Modules.Yuju.Admin'),
                    'icon' => 'icon-key',
                ],
                'input' => [
                    [
                        'type' => 'text',
                        'label' => $this->trans('Client ID', array(), 'Modules.Yuju.Admin'),
                        'name' => 'client_id',
                        'required' => true,
                        'desc' => $this->trans('Client ID proporcionado por Yuju', array(), 'Modules.Yuju.Admin'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->trans('Client Secret', array(), 'Modules.Yuju.Admin'),
                        'name' => 'client_secret',
                        'required' => true,
                        'desc' => $this->trans('Client Secret proporcionado por Yuju', array(), 'Modules.Yuju.Admin'),
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->trans('Ambiente', array(), 'Modules.Yuju.Admin'),
                        'name' => 'environment',
                        'options' => [
                            'query' => [
                                ['id' => 'sandbox', 'name' => 'Sandbox (Pruebas)'],
                                ['id' => 'production', 'name' => 'Producción'],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                        'desc' => $this->trans('Selecciona el ambiente de Yuju', array(), 'Modules.Yuju.Admin'),
                    ],
                ],
                'submit' => [
                    'title' => $this->trans('Guardar Configuración', array(), 'Modules.Yuju.Admin'),
                    'name' => 'submitOAuthConfig',
                ],
            ],
        ];

        $helper = new HelperForm();
        $helper->module = $this->module;
        $helper->name_controller = 'AdminYujuConfiguration';
        $helper->token = Tools::getAdminTokenLite('AdminYujuConfiguration');
        $helper->currentIndex = AdminController::$currentIndex;
        $helper->default_form_language = $this->context->language->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);
        $helper->title = $this->trans('Configuración OAuth', array(), 'Modules.Yuju.Admin');
        $helper->show_toolbar = false;
        $helper->toolbar_scroll = true;
        $helper->submit_action = 'submitOAuthConfig';

        $helper->fields_value = [
            'client_id' => YujuConfig::get('YUJU_API_CLIENT_ID'),
            'client_secret' => YujuConfig::get('YUJU_API_CLIENT_SECRET'),
            'environment' => YujuConfig::get('YUJU_API_ENVIRONMENT'),
        ];

        return $helper->generateForm([$fields_form]);
    }

    /**
     * Renderiza el formulario de configuración general.
     */
    public function renderGeneralForm()
    {
        $fields_form = [
            'form' => [
                'legend' => [
                    'title' => $this->trans('Configuración General', array(), 'Modules.Yuju.Admin'),
                    'icon' => 'icon-cogs',
                ],
                'input' => [
                    [
                        'type' => 'text',
                        'label' => $this->trans('Tamaño del Lote', array(), 'Modules.Yuju.Admin'),
                        'name' => 'batch_size',
                        'class' => 'fixed-width-sm',
                        'suffix' => 'productos',
                        'desc' => $this->trans('Número de productos a procesar por lote (1-1000)', array(), 'Modules.Yuju.Admin'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->trans('Frecuencia de Lotes', array(), 'Modules.Yuju.Admin'),
                        'name' => 'batch_frequency',
                        'class' => 'fixed-width-sm',
                        'suffix' => 'segundos',
                        'desc' => $this->trans('Tiempo entre lotes en segundos (mínimo 60)', array(), 'Modules.Yuju.Admin'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->trans('Frecuencia de Auditoría', array(), 'Modules.Yuju.Admin'),
                        'name' => 'audit_frequency',
                        'class' => 'fixed-width-sm',
                        'suffix' => 'segundos',
                        'desc' => $this->trans('Frecuencia de auditoría automática (86400 = diario)', array(), 'Modules.Yuju.Admin'),
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->trans('Notificaciones por Email', array(), 'Modules.Yuju.Admin'),
                        'name' => 'email_notifications',
                        'values' => [
                            ['id' => 'active_on', 'value' => 1, 'label' => $this->trans('Sí', array(), 'Modules.Yuju.Admin')],
                            ['id' => 'active_off', 'value' => 0, 'label' => $this->trans('No', array(), 'Modules.Yuju.Admin')],
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->trans('Email de Notificaciones', array(), 'Modules.Yuju.Admin'),
                        'name' => 'notification_email',
                        'desc' => $this->trans('Email donde recibir notificaciones de errores', array(), 'Modules.Yuju.Admin'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->trans('Umbral de Errores', array(), 'Modules.Yuju.Admin'),
                        'name' => 'error_threshold',
                        'class' => 'fixed-width-sm',
                        'suffix' => 'errores',
                        'desc' => $this->trans('Número de errores para enviar notificación', array(), 'Modules.Yuju.Admin'),
                    ],
                ],
                'submit' => [
                    'title' => $this->trans('Guardar Configuración', array(), 'Modules.Yuju.Admin'),
                    'name' => 'submitGeneralConfig',
                ],
            ],
        ];

        $helper = new HelperForm();
        $helper->module = $this->module;
        $helper->name_controller = 'AdminYujuConfiguration';
        $helper->token = Tools::getAdminTokenLite('AdminYujuConfiguration');
        $helper->currentIndex = AdminController::$currentIndex;
        $helper->default_form_language = $this->context->language->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);
        $helper->title = $this->trans('Configuración General', array(), 'Modules.Yuju.Admin');
        $helper->show_toolbar = false;
        $helper->toolbar_scroll = true;
        $helper->submit_action = 'submitGeneralConfig';

        $helper->fields_value = [
            'batch_size' => YujuConfig::get('YUJU_BATCH_SIZE'),
            'batch_frequency' => YujuConfig::get('YUJU_BATCH_FREQUENCY'),
            'audit_frequency' => YujuConfig::get('YUJU_AUDIT_FREQUENCY'),
            'email_notifications' => YujuConfig::get('YUJU_EMAIL_NOTIFICATIONS'),
            'notification_email' => YujuConfig::get('YUJU_NOTIFICATION_EMAIL'),
            'error_threshold' => YujuConfig::get('YUJU_ERROR_THRESHOLD'),
        ];

        return $helper->generateForm([$fields_form]);
    }

    /**
     * Obtiene los logs recientes para mostrar en el dashboard.
     */
    public function getRecentLogs($limit = 10)
    {
        $logger = new YujuLogger();

        return $logger->getLogsFromDatabase([], $limit);
    }

    /**
     * Obtiene estadísticas del módulo.
     */
    public function getModuleStats()
    {
        $logger = new YujuLogger();
        $stats = $logger->getLogStats();

        // Agregar estadísticas adicionales
        $stats['products_synced'] = $this->getProductsSyncedCount();
        $stats['orders_received'] = $this->getOrdersReceivedCount();
        $stats['last_sync'] = $this->getLastSyncTime();

        return $stats;
    }

    private function getProductsSyncedCount()
    {
        $sql = 'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'yuju_product_status` WHERE sync_status = \'synced\'';

        return (int) Db::getInstance()->getValue($sql);
    }

    private function getOrdersReceivedCount()
    {
        $sql = 'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'yuju_sync_logs`
                WHERE entity_type = \'orders\' AND DATE(start_time) = CURDATE()';

        return (int) Db::getInstance()->getValue($sql);
    }

    /**
     * Procesa la configuración principal del módulo.
     */
    private function processMainConfiguration()
    {
        $client_id = Tools::getValue('YUJU_CLIENT_ID');
        $client_secret = Tools::getValue('YUJU_CLIENT_SECRET');
        $environment = Tools::getValue('YUJU_ENVIRONMENT', 'production');
        
        $configs = [
            'YUJU_ENVIRONMENT' => $environment,
            'YUJU_AUTO_SYNC' => (int) Tools::getValue('YUJU_AUTO_SYNC'),
            'YUJU_SYNC_FREQUENCY' => (int) Tools::getValue('YUJU_SYNC_FREQUENCY'),
            'YUJU_BATCH_SIZE' => (int) Tools::getValue('YUJU_BATCH_SIZE'),
            'YUJU_BATCH_FREQUENCY' => (int) Tools::getValue('YUJU_BATCH_FREQUENCY'),
            'YUJU_MAX_DAILY_SYNCS' => (int) Tools::getValue('YUJU_MAX_DAILY_SYNCS'),
            'YUJU_EMAIL_NOTIFICATIONS' => (int) Tools::getValue('YUJU_EMAIL_NOTIFICATIONS'),
            'YUJU_NOTIFICATION_EMAIL' => trim((string) Tools::getValue('YUJU_NOTIFICATION_EMAIL')),
            'YUJU_NOTIFY_TOKEN' => (int) (bool) Tools::getValue('YUJU_NOTIFY_TOKEN'),
            'YUJU_NOTIFY_SYNC_SUMMARY' => (int) (bool) Tools::getValue('YUJU_NOTIFY_SYNC_SUMMARY'),
            'YUJU_NOTIFY_CRON_ERRORS' => (int) (bool) Tools::getValue('YUJU_NOTIFY_CRON_ERRORS'),
            'YUJU_NOTIFY_ORDER_STATUS' => (int) (bool) Tools::getValue('YUJU_NOTIFY_ORDER_STATUS'),
            'YUJU_LOG_LEVEL' => Tools::getValue('YUJU_LOG_LEVEL'),
            'YUJU_LOG_RETENTION' => (int) Tools::getValue('YUJU_LOG_RETENTION'),
            'YUJU_PRESTASHOP_STORE_ID' => (int) Tools::getValue('YUJU_PRESTASHOP_STORE_ID'),
            'YUJU_STORE_LANGUAGE' => Tools::getValue('YUJU_STORE_LANGUAGE'),
            'YUJU_SYNC_ENABLED' => (int) Tools::getValue('YUJU_SYNC_ENABLED'),
            'YUJU_SYNC_PRICES' => (int) Tools::getValue('YUJU_SYNC_PRICES'),
            'YUJU_SYNC_STOCK' => (int) Tools::getValue('YUJU_SYNC_STOCK'),
            'YUJU_SYNC_IMAGES' => (int) Tools::getValue('YUJU_SYNC_IMAGES'),
            'YUJU_SYNC_ORDERS' => (int) Tools::getValue('YUJU_SYNC_ORDERS'),
            'YUJU_ORDERS_SINCE_ENABLED' => (int) Tools::getValue('YUJU_ORDERS_SINCE_ENABLED', 1),
            'YUJU_ORDERS_SINCE_DATE' => trim((string) Tools::getValue('YUJU_ORDERS_SINCE_DATE', '')),
            'YUJU_CLEAN_HTML' => (int) Tools::getValue('YUJU_CLEAN_HTML'),
            'YUJU_ENABLE_BULK_RESEND_PENDING' => (int) Tools::getValue('YUJU_ENABLE_BULK_RESEND_PENDING'),
            'YUJU_DB_TRIGGERS_ENABLED' => (int) Tools::getValue('YUJU_DB_TRIGGERS_ENABLED', 1),
            'YUJU_EXT_MONITOR_ENABLED' => (int) Tools::getValue('YUJU_EXT_MONITOR_ENABLED'),
            'YUJU_EXT_MONITOR_INTERVAL' => (int) Tools::getValue('YUJU_EXT_MONITOR_INTERVAL', 60),
            'YUJU_LOGGING_ENABLED' => (int) Tools::getValue('YUJU_LOGGING_ENABLED'),
            'YUJU_AUDIT_ENABLED' => (int) Tools::getValue('YUJU_AUDIT_ENABLED'),
            'YUJU_AUDIT_UI_ENABLED' => (int) Tools::getValue('YUJU_AUDIT_UI_ENABLED'),
            'YUJU_AUDIT_STOCK' => (int) Tools::getValue('YUJU_AUDIT_STOCK'),
            'YUJU_AUDIT_PRICE' => (int) Tools::getValue('YUJU_AUDIT_PRICE'),
            'YUJU_AUDIT_IMAGES' => (int) Tools::getValue('YUJU_AUDIT_IMAGES'),
            'YUJU_AUDIT_SCHEDULE' => Tools::getValue('YUJU_AUDIT_SCHEDULE', 'daily'),
            'YUJU_AUDIT_TIMES_PER_PERIOD' => (int) Tools::getValue('YUJU_AUDIT_TIMES_PER_PERIOD', 1),
            'YUJU_GRAL_REPORT_ENABLED' => (int) Tools::getValue('YUJU_GRAL_REPORT_ENABLED'),
            'YUJU_GRAL_REPORT_MAX_DAILY' => (int) Tools::getValue('YUJU_GRAL_REPORT_MAX_DAILY', 2),
            'YUJU_GRAL_REPORT_ALLOW_RETRY' => (int) Tools::getValue('YUJU_GRAL_REPORT_ALLOW_RETRY'),
        ];

        $weekdaysRaw = Tools::getValue('YUJU_GRAL_REPORT_WEEKDAYS');
        if (!is_array($weekdaysRaw)) {
            $weekdaysRaw = [];
        }
        $weekdays = [];
        foreach ($weekdaysRaw as $d) {
            $di = (int) $d;
            if ($di >= 1 && $di <= 7) {
                $weekdays[$di] = $di;
            }
        }
        $weekdays = array_values($weekdays);
        sort($weekdays);
        if (empty($weekdays)) {
            $weekdays = [1, 2, 3, 4, 5, 6, 7];
        }
        $configs['YUJU_GRAL_REPORT_WEEKDAYS'] = implode(',', $weekdays);

        // Validaciones básicas
        if (empty($client_id) || empty($client_secret)) {
            $this->errors[] = $this->trans('Client ID y Client Secret son requeridos', array(), 'Modules.Yuju.Admin');
            return;
        }

        $allowedSchedules = ['hourly', 'daily', 'weekly'];
        if (!in_array($configs['YUJU_AUDIT_SCHEDULE'], $allowedSchedules, true)) {
            $this->errors[] = $this->trans('Periodicidad de auditoría inválida', array(), 'Modules.Yuju.Admin');
            return;
        }

        if ($configs['YUJU_AUDIT_TIMES_PER_PERIOD'] < 1 || $configs['YUJU_AUDIT_TIMES_PER_PERIOD'] > 24) {
            $this->errors[] = $this->trans('Veces por periodo de auditoría debe estar entre 1 y 24', array(), 'Modules.Yuju.Admin');
            return;
        }

        if ($configs['YUJU_AUDIT_ENABLED'] && !$configs['YUJU_AUDIT_STOCK'] && !$configs['YUJU_AUDIT_PRICE'] && !$configs['YUJU_AUDIT_IMAGES']) {
            $this->errors[] = $this->trans('Debe habilitar al menos un campo de auditoría (stock, precio o imágenes)', array(), 'Modules.Yuju.Admin');
            return;
        }

        if ($configs['YUJU_BATCH_SIZE'] < 1 || $configs['YUJU_BATCH_SIZE'] > 500) {
            $this->errors[] = $this->trans('El tamaño del lote debe estar entre 1 y 500', array(), 'Modules.Yuju.Admin');
            return;
        }

        if ($configs['YUJU_SYNC_FREQUENCY'] < 60) {
            $this->errors[] = $this->trans('La frecuencia mínima es de 60 segundos', array(), 'Modules.Yuju.Admin');
            return;
        }
        
        if ($configs['YUJU_BATCH_FREQUENCY'] < 30 || $configs['YUJU_BATCH_FREQUENCY'] > 3600) {
            $this->errors[] = $this->trans('La frecuencia entre lotes debe estar entre 30 y 3600 segundos', array(), 'Modules.Yuju.Admin');
            return;
        }
        
        if ($configs['YUJU_MAX_DAILY_SYNCS'] < 1 || $configs['YUJU_MAX_DAILY_SYNCS'] > 2) {
            $this->errors[] = $this->trans('El máximo de descargas diarias de ofertas debe ser 1 o 2 (límite API Yuju)', array(), 'Modules.Yuju.Admin');
            return;
        }

        if ($configs['YUJU_EXT_MONITOR_INTERVAL'] < 5 || $configs['YUJU_EXT_MONITOR_INTERVAL'] > 10080) {
            $this->errors[] = $this->trans('El intervalo del monitoreo de cambios externos debe estar entre 5 y 10080 minutos', array(), 'Modules.Yuju.Admin');
            return;
        }

        // Vacío = volver al valor por defecto (7 días antes de la instalación).
        if ($configs['YUJU_ORDERS_SINCE_DATE'] !== '' && !Validate::isDateFormat($configs['YUJU_ORDERS_SINCE_DATE'])) {
            $this->errors[] = $this->trans('La fecha de inicio de órdenes no es válida (AAAA-MM-DD)', array(), 'Modules.Yuju.Admin');
            return;
        }

        if ($configs['YUJU_GRAL_REPORT_MAX_DAILY'] < 1 || $configs['YUJU_GRAL_REPORT_MAX_DAILY'] > 2) {
            $this->errors[] = $this->trans('El reporte general admite máximo 2 solicitudes por día (UTC)', array(), 'Modules.Yuju.Admin');
            return;
        }

        if ($configs['YUJU_NOTIFICATION_EMAIL'] === '') {
            $configs['YUJU_NOTIFICATION_EMAIL'] = YujuConfig::DEFAULT_NOTIFICATION_EMAIL;
        }
        if (!Validate::isEmail($configs['YUJU_NOTIFICATION_EMAIL'])) {
            $this->errors[] = $this->trans('El email de notificaciones no es válido', array(), 'Modules.Yuju.Admin');
            return;
        }

        try {
            // Detectar cambio de cuenta (Client ID o Secret distintos a los guardados).
            $prev_row = Db::getInstance()->getRow(
                'SELECT client_id, client_secret FROM `' . _DB_PREFIX_ . 'yuju_oauth_tokens` ORDER BY id DESC'
            );
            $prev_id = (string) YujuConfig::get('YUJU_CLIENT_ID', $prev_row['client_id'] ?? '');
            $prev_secret = (string) YujuConfig::get('YUJU_CLIENT_SECRET', $prev_row['client_secret'] ?? '');
            $credentials_changed = ($prev_id !== '' && $prev_id !== (string) $client_id)
                || ($prev_secret !== '' && $prev_secret !== (string) $client_secret)
                || (($prev_row['client_id'] ?? $client_id) !== (string) $client_id);

            if ($credentials_changed) {
                // Reemplaza la cuenta: guarda credenciales nuevas en todas las llaves
                // y elimina el token de la cuenta anterior.
                $oauth_replace = new YujuOAuth();
                $oauth_replace->updateCredentials($client_id, $client_secret);
            }

            // Guardar credenciales OAuth tambien en YujuConfig.
            // YujuOAuth::__construct() lee YUJU_CLIENT_ID/YUJU_CLIENT_SECRET desde YujuConfig.
            YujuConfig::set('YUJU_CLIENT_ID', $client_id, 'string');
            YujuConfig::set('YUJU_CLIENT_SECRET', $client_secret, 'string');

            // Guardar configuraciones en YujuConfig
            foreach ($configs as $key => $value) {
                YujuConfig::set($key, $value, 'string');
            }
            
            // Guardar/actualizar client_id y client_secret en la tabla yuju_oauth_tokens
            $table_name = _DB_PREFIX_ . 'yuju_oauth_tokens';
            
            // Verificar si existe un registro
            $oauth_record = Db::getInstance()->getRow(
                "SELECT id FROM `{$table_name}` ORDER BY id DESC"
            );
            
            $oauth_data = [
                'client_id' => pSQL($client_id),
                'client_secret' => pSQL($client_secret),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            
            if ($oauth_record) {
                // Actualizar registro existente
                Db::getInstance()->update(
                    'yuju_oauth_tokens',
                    $oauth_data,
                    'id = ' . (int) $oauth_record['id']
                );
            } else {
                // Crear nuevo registro
                $oauth_data['created_at'] = date('Y-m-d H:i:s');
                Db::getInstance()->insert('yuju_oauth_tokens', $oauth_data);
            }

            $this->confirmations[] = $this->trans('Configuración guardada correctamente', array(), 'Modules.Yuju.Admin');

            require_once _PS_MODULE_DIR_ . 'yuju/classes/YujuDbTriggers.php';
            $triggers = YujuDbTriggers::sync();
            if (!$triggers['success']) {
                $this->warnings[] = 'No se pudieron actualizar los triggers de la base de datos: ' . implode(' | ', $triggers['errors']);
            }

            $logger = new YujuLogger();
            $logger->info('Configuración principal actualizada', [
                'environment' => $configs['YUJU_ENVIRONMENT'],
                'client_id' => substr($client_id, 0, 8) . '...',
                'auto_sync' => $configs['YUJU_AUTO_SYNC'],
                'batch_size' => $configs['YUJU_BATCH_SIZE'],
            ]);
        } catch (Exception $e) {
            $this->errors[] = $this->trans('Error al guardar configuración: ', array(), 'Modules.Yuju.Admin') . $e->getMessage();
        }
    }



    private function getLastSyncTime()
    {
        $sql = 'SELECT MAX(start_time) FROM `' . _DB_PREFIX_ . 'yuju_sync_logs` WHERE entity_type = \'products\'';

        return Db::getInstance()->getValue($sql);
    }

    /**
     * @return array<int, array{file:string,label:string,description:string}>
     */
    private function getCronScriptsCatalog()
    {
        $cronDir = dirname(__FILE__) . '/../../cron';
        $files = glob($cronDir . '/*.php');
        if (!is_array($files)) {
            return [];
        }

        $meta = [
            'cron.php' => [
                'label' => 'cron.php',
                'description' => 'Cron principal: ejecuta la sincronización y las tareas programadas de auditoría/reportes cuando corresponden. Programar cada 5 minutos; combinar con process_queue.php.',
                'required_mode' => 'programar',
            ],
            'process_queue.php' => [
                'label' => 'process_queue.php',
                'description' => 'Worker dedicado de cola (create/update/delete → Yuju). Respeta YUJU_BATCH_SIZE. Recomendado en crontab cada 1–5 minutos.',
                'required_mode' => 'programar',
            ],
            'check_token.php' => [
                'label' => 'check_token.php',
                'description' => 'Script legado: no se encontró ninguna llamada desde cron.php ni otra referencia activa. No programar; revisar antes de eliminarlo.',
                'required_mode' => 'interno',
            ],
            'sync.php' => [
                'label' => 'sync.php',
                'description' => 'Sincronización legacy/incremental. Útil para pruebas manuales, no recomendado en crontab si ya usas cron.php.',
                'required_mode' => 'manual',
            ],
            'sync_products.php' => [
                'label' => 'sync_products.php',
                'description' => 'Sincronización de productos que cron.php invoca cuando corresponde. No programar por separado; ejecutar manualmente solo si se necesita una sincronización puntual.',
                'required_mode' => 'interno',
            ],
            'audit_offers.php' => [
                'label' => 'audit_offers.php',
                'description' => 'Tarea interna de cron.php: audita ofertas según la programación configurada. No agregar otro cron para este archivo; --force queda para ejecución puntual.',
                'required_mode' => 'interno',
            ],
            'external_monitor.php' => [
                'label' => 'external_monitor.php',
                'description' => 'Tarea interna de cron.php: monitoreo de cambios externos (Excel/importadores). Compara los productos modificados en la ventana configurada y envía solo las diferencias. No programar por separado; --force es para ejecución puntual.',
                'required_mode' => 'interno',
            ],
            'gral_report.php' => [
                'label' => 'gral_report.php',
                'description' => 'Tarea interna de cron.php: solicita/procesa reportes generales según configuración y cuota diaria. No programar por separado; --force es para ejecución puntual.',
                'required_mode' => 'interno',
            ],
            'sync_to_yuju.php' => [
                'label' => 'sync_to_yuju.php',
                'description' => 'Sincroniza una descarga específica hacia Yuju por download_id. Herramienta puntual.',
                'required_mode' => 'manual',
            ],
            'check_sync_status.php' => [
                'label' => 'check_sync_status.php',
                'description' => 'Consulta estado de una sincronización puntual (diagnóstico).',
                'required_mode' => 'manual',
            ],
            'retry_download.php' => [
                'label' => 'retry_download.php',
                'description' => 'Reintenta una descarga fallida desde logs. Uso manual en incidentes.',
                'required_mode' => 'manual',
            ],
            'reset_sync.php' => [
                'label' => 'reset_sync.php',
                'description' => 'Resetea contadores/estado de sincronización. Solo mantenimiento.',
                'required_mode' => 'manual',
            ],
            'migrate_config.php' => [
                'label' => 'migrate_config.php',
                'description' => 'Migración de configuración histórica. Ejecutar una sola vez en actualizaciones.',
                'required_mode' => 'one_time',
            ],
            'webhook_manager.php' => [
                'label' => 'webhook_manager.php',
                'description' => 'API auxiliar para gestión de webhooks desde panel. No es cron recurrente.',
                'required_mode' => 'interno',
            ],
            'check_webhook_orders.php' => [
                'label' => 'check_webhook_orders.php',
                'description' => 'Auditoría de órdenes recibidas por webhook. Diagnóstico/manual.',
                'required_mode' => 'manual',
            ],
            'create_order_from_webhook.php' => [
                'label' => 'create_order_from_webhook.php',
                'description' => 'Crea orden PS desde un webhook específico. Herramienta operativa manual.',
                'required_mode' => 'manual',
            ],
            'delete_order.php' => [
                'label' => 'delete_order.php',
                'description' => 'Elimina orden de PrestaShop vía endpoint técnico. Uso manual.',
                'required_mode' => 'manual',
            ],
            'fetch_order_details.php' => [
                'label' => 'fetch_order_details.php',
                'description' => 'Trae detalles completos de orden desde API Yuju para depuración.',
                'required_mode' => 'manual',
            ],
            'fix_orders_shop.php' => [
                'label' => 'fix_orders_shop.php',
                'description' => 'Corrige órdenes con id_shop inválido. Script de mantenimiento puntual.',
                'required_mode' => 'manual',
            ],
            'get_sync_details.php' => [
                'label' => 'get_sync_details.php',
                'description' => 'Obtiene detalle de una sincronización específica (consulta).',
                'required_mode' => 'interno',
            ],
            'inspect_yuju_json.php' => [
                'label' => 'inspect_yuju_json.php',
                'description' => 'Inspector CLI de JSON de Yuju/CloudFront. Solo diagnóstico.',
                'required_mode' => 'manual',
            ],
            'inspect_yuju_json_web.php' => [
                'label' => 'inspect_yuju_json_web.php',
                'description' => 'Inspector web de JSON Yuju. Solo diagnóstico.',
                'required_mode' => 'manual',
            ],
            'manage_webhook_orders.php' => [
                'label' => 'manage_webhook_orders.php',
                'description' => 'UI técnica para administrar órdenes de webhook. Herramienta manual.',
                'required_mode' => 'manual',
            ],
            'check_order_23.php' => [
                'label' => 'check_order_23.php',
                'description' => 'Script de diagnóstico específico para una orden puntual.',
                'required_mode' => 'manual',
            ],
        ];

        $rows = [];
        foreach ($files as $full) {
            $file = basename($full);
            if ($file === 'index.php' || $file === 'run_cron_job.php') {
                continue;
            }

            $m = isset($meta[$file]) ? $meta[$file] : [
                'label' => $file,
                'description' => 'Script técnico del módulo.',
                'required_mode' => 'manual',
            ];

            $rows[] = [
                'file' => $file,
                'label' => $m['label'],
                'description' => $m['description'],
                'required_mode' => $m['required_mode'],
            ];
        }

        usort($rows, function ($a, $b) {
            return strcmp((string) $a['file'], (string) $b['file']);
        });

        return $rows;
    }

    /**
     * @return string
     */
    private function getCronRunsRegistryPath()
    {
        return dirname(__FILE__) . '/../../cache/yuju_cron_runs.json';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readCronRunsRegistry()
    {
        $path = $this->getCronRunsRegistryPath();
        if (!is_file($path)) {
            return [];
        }

        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, array<string, mixed>> $data
     *
     * @return void
     */
    private function writeCronRunsRegistry(array $data)
    {
        $path = $this->getCronRunsRegistryPath();
        @file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param string $script
     * @param string $status
     * @param int $durationMs
     * @param string $output
     *
     * @return void
     */
    private function registerCronRun($script, $status, $durationMs, $output)
    {
        $all = $this->readCronRunsRegistry();
        $all[(string) $script] = [
            'ran_at' => date('Y-m-d H:i:s'),
            'status' => (string) $status,
            'duration_ms' => (int) $durationMs,
            'output_excerpt' => mb_substr((string) $output, 0, 8000),
        ];
        $this->writeCronRunsRegistry($all);
    }

    /**
     * Verifica el estado del token y genera alertas si es necesario
     */
    private function checkTokenStatus($oauth)
    {
        $alerts = [];
        
        try {
            $oauth_data = $oauth->getStoredTokenData();
            
            if (!$oauth_data || empty($oauth_data['access_token'])) {
                $this->warnings[] = $this->trans(
                    'No se ha configurado la conexión con Yuju. Por favor, configure las credenciales OAuth.',
                    [],
                    'Modules.Yuju.Admin'
                );
                return $alerts;
            }
            
            // Verificar si el token está expirado
            if ($oauth->isTokenExpired($oauth_data)) {
                $this->errors[] = $this->trans(
                    'El token de acceso a Yuju ha EXPIRADO. Es necesario reconectar inmediatamente desde la sección OAuth.',
                    [],
                    'Modules.Yuju.Admin'
                );
                $alerts['expired'] = true;
            }
            // Verificar si el token expirará pronto (menos de 24 horas)
            elseif ($oauth->needsRenewal(86400)) {
                $expires_at = isset($oauth_data['token_expires']) ? $oauth_data['token_expires'] : null;
                
                if ($expires_at) {
                    $remaining_time = strtotime($expires_at) - time();
                    $remaining_hours = floor($remaining_time / 3600);
                    
                    // Solo mostrar si quedan más de 2 horas
                    if ($remaining_hours > 2) {
                        $message = $this->trans(
                            'El token de acceso a Yuju expirará pronto',
                            [],
                            'Modules.Yuju.Admin'
                        );
                        
                        $message .= ' (' . $this->trans('aproximadamente %d horas restantes', [$remaining_hours], 'Modules.Yuju.Admin') . ')';
                        $message .= '. ' . $this->trans('Se recomienda reconectar desde la sección OAuth.', [], 'Modules.Yuju.Admin');
                        
                        $this->warnings[] = $message;
                        $alerts['expiring_soon'] = true;
                    }
                }
            }
            // Verificar si el token expirará en los próximos 7 días
            elseif ($oauth->needsRenewal(604800)) {
                $expires_at = isset($oauth_data['token_expires']) ? $oauth_data['token_expires'] : null;
                
                if ($expires_at) {
                    $remaining_time = strtotime($expires_at) - time();
                    $remaining_days = floor($remaining_time / 86400);
                    
                    $this->informations[] = $this->trans(
                        'El token de acceso expirará en %d días. Planifique reconectar pronto.',
                        [$remaining_days],
                        'Modules.Yuju.Admin'
                    );
                    $alerts['renewal_reminder'] = true;
                }
            }
            
        } catch (Exception $e) {
            $this->errors[] = $this->trans(
                'Error al verificar el estado del token: %s',
                [$e->getMessage()],
                'Modules.Yuju.Admin'
            );
        }
        
        return $alerts;
    }

    /**
     * Devuelve la lista de hooks que el módulo Yuju necesita tener registrados,
     * con su estado actual (registrado o no) e información para la UI.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function getYujuHooksStatus()
    {
        $required = [
            'actionProductUpdate' => [
                'label' => 'Producto actualizado',
                'description' => 'Encola cambios de producto y los envía en segundo plano.',
                'critical' => true,
            ],
            'actionProductDelete' => [
                'label' => 'Producto eliminado',
                'description' => 'Encola la retirada del producto de Yuju.',
                'critical' => false,
            ],
            'actionUpdateQuantity' => [
                'label' => 'Stock actualizado',
                'description' => 'Encola stock de productos simples y de cada variación identificada por id_product_attribute, sin bloquear el checkout.',
                'critical' => true,
            ],
            'actionProductAttributeUpdate' => [
                'label' => 'Variación actualizada',
                'description' => 'Valida y encola el precio y stock de cada variación de forma independiente.',
                'critical' => true,
            ],
            'displayBackOfficeHeader' => [
                'label' => 'Cabecera back office',
                'description' => 'Carga recursos y mantiene el intento diferido de crear el transportista Yuju.',
                'critical' => false,
            ],
            'displayAdminProductsExtra' => [
                'label' => 'Pestaña en ficha de producto',
                'description' => 'Muestra la pestaña Yuju en la ficha de producto del back office.',
                'critical' => false,
            ],
        ];

        $module_id = 0;
        if (isset($this->module) && $this->module && !empty($this->module->id)) {
            $module_id = (int) $this->module->id;
        } else {
            $row = Db::getInstance()->getRow(
                'SELECT `id_module` FROM `' . _DB_PREFIX_ . 'module` WHERE `name` = "yuju"'
            );
            $module_id = !empty($row['id_module']) ? (int) $row['id_module'] : 0;
        }

        $rows = [];
        foreach ($required as $hook_name => $info) {
            $hook_id = 0;
            try {
                $hook_id = (int) Hook::getIdByName($hook_name);
            } catch (Exception $e) {
                $hook_id = 0;
            }

            $registered = false;
            if ($hook_id > 0 && $module_id > 0) {
                $reg_row = Db::getInstance()->getRow(
                    'SELECT `id_module` FROM `' . _DB_PREFIX_ . 'hook_module`'
                    . ' WHERE `id_hook` = ' . $hook_id
                    . ' AND `id_module` = ' . $module_id
                );
                $registered = !empty($reg_row);
            }

            $rows[] = [
                'name' => $hook_name,
                'label' => $info['label'],
                'description' => $info['description'],
                'critical' => !empty($info['critical']),
                'registered' => $registered,
            ];
        }

        return $rows;
    }

    /**
     * AJAX: devuelve el estado de los hooks requeridos por Yuju.
     */
    public function ajaxProcessGetYujuHooksStatus()
    {
        try {
            $hooks = $this->getYujuHooksStatus();
            $all_ok = true;
            foreach ($hooks as $h) {
                if (empty($h['registered'])) {
                    $all_ok = false;
                    break;
                }
            }
            $this->yujuAjaxDie(json_encode([
                'success' => true,
                'hooks' => $hooks,
                'all_active' => $all_ok,
            ]));
        } catch (Exception $e) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ]));
        }
    }

    /**
     * AJAX: registra (activa) un hook específico para el módulo Yuju.
     */
    public function ajaxProcessRegisterYujuHook()
    {
        $hook_name = trim((string) Tools::getValue('hook', ''));
        $allowed_hooks = array_column($this->getYujuHooksStatus(), 'name');

        if ($hook_name === '' || !in_array($hook_name, $allowed_hooks, true)) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'Hook no válido o no permitido.',
            ]));
        }

        if (!isset($this->module) || !$this->module) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'No se pudo cargar la instancia del módulo Yuju.',
            ]));
        }

        try {
            $registered_now = (bool) $this->module->registerHook($hook_name);

            // Verificar de nuevo con consulta directa por si el método devolvió true
            // pero la inserción no se reflejó (o ya estaba registrado previamente).
            $status_after = null;
            foreach ($this->getYujuHooksStatus() as $h) {
                if ($h['name'] === $hook_name) {
                    $status_after = $h;
                    break;
                }
            }

            $this->yujuAjaxDie(json_encode([
                'success' => !empty($status_after['registered']),
                'message' => !empty($status_after['registered'])
                    ? 'Hook activado correctamente.'
                    : 'No se pudo activar el hook. Revise permisos o vuelva a intentar.',
                'hook' => $hook_name,
                'registered_now' => $registered_now,
                'status' => $status_after,
            ]));
        } catch (Exception $e) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'Excepción al registrar el hook: ' . $e->getMessage(),
                'hook' => $hook_name,
            ]));
        }
    }

    /**
     * Devuelve la lista de tablas requeridas por el módulo Yuju con
     * indicación de existencia en la base de datos.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function getYujuTablesStatus()
    {
        $tables = [
            'yuju_oauth_tokens' => [
                'label' => 'Tokens OAuth',
                'description' => 'Almacena los tokens OAuth para conectar con Yuju.',
                'critical' => true,
            ],
            'yuju_product_status' => [
                'label' => 'Estado de productos',
                'description' => 'Estado de sincronización por producto (Yuju ID, errores, fechas).',
                'critical' => true,
            ],
            'yuju_product_sync_history' => [
                'label' => 'Historial de sincronización',
                'description' => 'Historial detallado de envíos a Yuju por producto.',
                'critical' => true,
            ],
            'yuju_sync_queue' => [
                'label' => 'Cola de sincronización',
                'description' => 'Cola de productos pendientes de enviar a Yuju.',
                'critical' => true,
            ],
            'yuju_sync_logs' => [
                'label' => 'Logs de sincronización',
                'description' => 'Registro de eventos de la cola/sincronización.',
                'critical' => false,
            ],
            'yuju_logs' => [
                'label' => 'Logs del módulo',
                'description' => 'Logs generales del módulo Yuju.',
                'critical' => false,
            ],
            'yuju_category_mapping' => [
                'label' => 'Mapeo de categorías',
                'description' => 'Asociación entre categorías de PrestaShop y Yuju.',
                'critical' => true,
            ],
            'yuju_product_mapping' => [
                'label' => 'Mapeo de productos',
                'description' => 'Asociación entre productos PrestaShop y Yuju (datos transformados).',
                'critical' => false,
            ],
            'yuju_attribute_mapping' => [
                'label' => 'Mapeo de atributos',
                'description' => 'Mapeo de atributos/combinaciones.',
                'critical' => false,
            ],
            'yuju_attribute_value_mapping' => [
                'label' => 'Mapeo de valores de atributos',
                'description' => 'Mapeo de valores de atributos PrestaShop ↔ Yuju.',
                'critical' => false,
            ],
            'yuju_categories_cache' => [
                'label' => 'Caché de categorías Yuju',
                'description' => 'Caché de categorías traídas desde Yuju.',
                'critical' => false,
            ],
            'yuju_attributes_cache' => [
                'label' => 'Caché de atributos Yuju',
                'description' => 'Caché de atributos traídos desde Yuju.',
                'critical' => false,
            ],
            'yuju_attribute_values_cache' => [
                'label' => 'Caché de valores de atributos',
                'description' => 'Caché de valores de atributos de Yuju.',
                'critical' => false,
            ],
            'yuju_configuration' => [
                'label' => 'Configuración propia',
                'description' => 'Configuración interna del módulo.',
                'critical' => false,
            ],
            'yuju_webhook_logs' => [
                'label' => 'Logs de webhooks',
                'description' => 'Webhooks recibidos desde Yuju.',
                'critical' => true,
            ],
            'yuju_webhook_registrations' => [
                'label' => 'Webhooks registrados',
                'description' => 'Lista de webhooks registrados en Yuju.',
                'critical' => false,
            ],
            'yuju_order_mapping' => [
                'label' => 'Mapeo de pedidos',
                'description' => 'Mapeo de pedidos PrestaShop ↔ Yuju.',
                'critical' => false,
            ],
            'yuju_order_status_mapping' => [
                'label' => 'Mapeo de estados de pedido',
                'description' => 'Mapeo de estados de pedido entre PrestaShop y Yuju.',
                'critical' => false,
            ],
            'yuju_audit_runs' => [
                'label' => 'Auditorías de ofertas',
                'description' => 'Historial de ejecuciones de auditoría (stock/precio/imágenes).',
                'critical' => false,
            ],
            'yuju_audit_run_details' => [
                'label' => 'Detalle de auditorías',
                'description' => 'Detalle por producto de cada auditoría de ofertas.',
                'critical' => false,
            ],
            'yuju_product_reports' => [
                'label' => 'Reportes generales de productos',
                'description' => 'Histórico de products-gral-report (JSONL, máx. 2/día UTC).',
                'critical' => false,
            ],
        ];

        $rows = [];
        foreach ($tables as $name => $info) {
            $full = _DB_PREFIX_ . $name;
            $exists = false;
            try {
                $check = Db::getInstance()->executeS('SHOW TABLES LIKE "' . pSQL($full) . '"');
                $exists = !empty($check);
            } catch (Exception $e) {
                $exists = false;
            }
            $rows[] = [
                'name' => $name,
                'full_name' => $full,
                'label' => $info['label'],
                'description' => $info['description'],
                'critical' => !empty($info['critical']),
                'exists' => $exists,
            ];
        }

        return $rows;
    }

    /**
     * AJAX: devuelve el estado de las tablas requeridas por Yuju.
     */
    public function ajaxProcessGetYujuTablesStatus()
    {
        try {
            $tables = $this->getYujuTablesStatus();
            $all_present = true;
            foreach ($tables as $t) {
                if (empty($t['exists'])) {
                    $all_present = false;
                    break;
                }
            }
            $this->yujuAjaxDie(json_encode([
                'success' => true,
                'tables' => $tables,
                'all_present' => $all_present,
            ]));
        } catch (Exception $e) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ]));
        }
    }

    /**
     * AJAX: catálogo de tablas + metadatos para el modal de revisión de esquema.
     */
    public function ajaxProcessGetYujuSchemaReviewCatalog()
    {
        try {
            require_once _PS_MODULE_DIR_ . 'yuju/classes/YujuSchemaRepair.php';
            $repair = new YujuSchemaRepair();
            $statusRows = $this->getYujuTablesStatus();
            $expectedFromSql = $repair->getExpectedTableNames();

            $catalog = [];
            foreach ($statusRows as $row) {
                $catalog[] = [
                    'name' => $row['name'],
                    'full_name' => $row['full_name'],
                    'label' => $row['label'],
                    'description' => $row['description'],
                    'critical' => !empty($row['critical']),
                    'exists' => !empty($row['exists']),
                    'has_definition' => in_array($row['name'], $expectedFromSql, true),
                ];
            }

            $this->yujuAjaxDie(json_encode([
                'success' => true,
                'tables' => $catalog,
                'total' => count($catalog),
            ]));
        } catch (Exception $e) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ]));
        }
    }

    /**
     * AJAX: revisa/repara UNA tabla (crear si falta + agregar columnas ausentes).
     */
    public function ajaxProcessRepairYujuTableSchema()
    {
        $table = trim((string) Tools::getValue('table', ''));
        $allowed = array_column($this->getYujuTablesStatus(), 'name');

        if ($table === '' || !in_array($table, $allowed, true)) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'Tabla no válida o no permitida.',
            ]));
        }

        try {
            require_once _PS_MODULE_DIR_ . 'yuju/classes/YujuSchemaRepair.php';
            $repair = new YujuSchemaRepair();
            $report = $repair->repairTable($table);
            $this->yujuAjaxDie(json_encode([
                'success' => !empty($report['success']),
                'report' => $report,
            ]));
        } catch (Exception $e) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => $e->getMessage(),
                'report' => [
                    'table' => $table,
                    'status' => 'error',
                    'message' => $e->getMessage(),
                    'actions' => [],
                ],
            ]));
        }
    }

    /**
     * AJAX: crea una tabla específica de Yuju desde sql/install.sql.
     */
    public function ajaxProcessCreateYujuTable()
    {
        $table = trim((string) Tools::getValue('table', ''));
        $allowed = array_column($this->getYujuTablesStatus(), 'name');

        if ($table === '' || !in_array($table, $allowed, true)) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'Tabla no válida o no permitida.',
            ]));
        }

        $sql_file = _PS_MODULE_DIR_ . 'yuju/sql/install.sql';
        if (!is_readable($sql_file)) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'No se pudo leer sql/install.sql en el módulo.',
            ]));
        }

        $sql = (string) file_get_contents($sql_file);
        $sql = str_replace(['PREFIX_', 'ENGINE_TYPE'], [_DB_PREFIX_, _MYSQL_ENGINE_], $sql);

        $statement = $this->extractCreateTableStatement($sql, _DB_PREFIX_ . $table);
        if ($statement === null) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'No se encontró la definición de la tabla en install.sql.',
            ]));
        }

        $ok = false;
        $err = '';
        try {
            $ok = (bool) Db::getInstance()->execute($statement);
            if (!$ok) {
                $err = Db::getInstance()->getMsgError();
            }
        } catch (Exception $e) {
            $ok = false;
            $err = $e->getMessage();
        }

        // Verificación posterior real (existe / no existe).
        $exists_now = false;
        try {
            $check = Db::getInstance()->executeS('SHOW TABLES LIKE "' . pSQL(_DB_PREFIX_ . $table) . '"');
            $exists_now = !empty($check);
        } catch (Exception $e) {
            // ignore
        }

        $this->yujuAjaxDie(json_encode([
            'success' => $exists_now,
            'message' => $exists_now
                ? 'Tabla creada correctamente.'
                : 'No se pudo crear la tabla. ' . ($err !== '' ? $err : 'Revise permisos MySQL.'),
            'table' => $table,
            'exists' => $exists_now,
        ]));
    }

    /**
     * AJAX: crea todas las tablas faltantes ejecutando sql/install.sql íntegro
     * (usa CREATE TABLE IF NOT EXISTS, es idempotente).
     */
    public function ajaxProcessCreateAllYujuTables()
    {
        if (!isset($this->module) || !$this->module || !method_exists($this->module, 'ensureAllYujuTables')) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'No se pudo cargar el módulo Yuju.',
            ]));
        }

        $result = $this->module->ensureAllYujuTables();

        $after = $this->getYujuTablesStatus();
        $all_present = true;
        foreach ($after as $t) {
            if (empty($t['exists'])) {
                $all_present = false;
                break;
            }
        }

        $this->yujuAjaxDie(json_encode([
            'success' => $all_present,
            'message' => $all_present
                ? 'Todas las tablas requeridas están presentes.'
                : 'Algunas tablas siguen sin crearse. Revise los detalles.',
            'tables' => $after,
            'all_present' => $all_present,
            'executed' => isset($result['executed']) ? (int) $result['executed'] : 0,
            'errors' => isset($result['errors']) ? $result['errors'] : [],
        ]));
    }

    /**
     * Extrae la sentencia CREATE TABLE IF NOT EXISTS para una tabla concreta
     * dentro del SQL combinado de install.sql (ya sustituido el prefijo).
     *
     * @param string $sql
     * @param string $fullTableName
     *
     * @return string|null
     */
    private function extractCreateTableStatement($sql, $fullTableName)
    {
        $needle = 'CREATE TABLE IF NOT EXISTS `' . $fullTableName . '`';
        $pos = strpos($sql, $needle);
        if ($pos === false) {
            // Buscar variantes con o sin backticks/IF NOT EXISTS
            $needle_alt = 'CREATE TABLE `' . $fullTableName . '`';
            $pos = strpos($sql, $needle_alt);
            if ($pos === false) {
                return null;
            }
        }

        // Avanzar hasta el primer `;` que cierra la sentencia.
        $semicolon_pos = strpos($sql, ';', $pos);
        if ($semicolon_pos === false) {
            return null;
        }

        $statement = trim(substr($sql, $pos, $semicolon_pos - $pos));
        if ($statement === '') {
            return null;
        }

        return $statement;
    }

    /**
     * AJAX: registra todos los hooks faltantes del módulo Yuju.
     */
    public function ajaxProcessRegisterAllYujuHooks()
    {
        if (!isset($this->module) || !$this->module) {
            $this->yujuAjaxDie(json_encode([
                'success' => false,
                'message' => 'No se pudo cargar la instancia del módulo Yuju.',
            ]));
        }

        $before = $this->getYujuHooksStatus();
        $attempted = [];
        foreach ($before as $h) {
            if (empty($h['registered'])) {
                try {
                    $this->module->registerHook($h['name']);
                } catch (Exception $e) {
                    // continuar con el siguiente
                }
                $attempted[] = $h['name'];
            }
        }

        $after = $this->getYujuHooksStatus();
        $all_ok = true;
        foreach ($after as $h) {
            if (empty($h['registered'])) {
                $all_ok = false;
                break;
            }
        }

        $this->yujuAjaxDie(json_encode([
            'success' => true,
            'attempted' => $attempted,
            'hooks' => $after,
            'all_active' => $all_ok,
            'message' => $all_ok
                ? 'Todos los hooks requeridos están activos.'
                : 'Algunos hooks siguen sin activarse. Revise los logs.',
        ]));
    }
}
