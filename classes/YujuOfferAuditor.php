<?php
/**
 * Auditor de ofertas Yuju vs PrestaShop.
 * PrestaShop es la fuente de verdad: solo se corrige Yuju (nunca se escribe en PS).
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/YujuLogger.php';
require_once dirname(__FILE__) . '/YujuOAuth.php';
require_once dirname(__FILE__) . '/YujuApiClient.php';
require_once dirname(__FILE__) . '/YujuProductGralReport.php';
require_once dirname(__FILE__) . '/YujuProductOfferReport.php';
require_once dirname(__FILE__) . '/../config/config.php';

class YujuOfferAuditor
{
    const CACHE_OFFERS_FILE = 'yuju_products.json';
    const CACHE_MAX_AGE = 43200; // 12h (legacy offer-report; la auditoría usa gral-report)

    /** Mensaje cuando Yuju rechazaría un cambio de precio abrupto (0 o >50%). */
    const PRICE_SECURITY_MSG = 'yuju por cuestiones de seguridad no permite cambios abruptos de precio mayores al 50%';

    /** @var YujuApiClient */
    protected $api;

    /** @var YujuLogger */
    protected $logger;

    /** @var string */
    protected $cacheDir;

    /** @var int */
    protected $activeBulkRunId = 0;

    /**
     * Campos extra que se guardan en el histórico de cada tarea masiva creada
     * por esta instancia (p. ej. 'source' => 'external_monitor').
     *
     * @var array
     */
    protected $bulkTaskExtra = [];

    /** Límite de llamadas de creación por operación para aislar ofertas rechazadas. */
    const BULK_SUBMIT_MAX_CALLS = 60;

    /** Contador de llamadas de envío en la operación actual. */
    protected $bulkSubmitCalls = 0;

    /** @var array|null Mapeo activo hacia el campo Yuju "price" (null = aún no consultado). */
    protected $priceMappingCache = null;

    public function __construct()
    {
        $this->api = new YujuApiClient();
        $this->logger = new YujuLogger();
        $this->cacheDir = dirname(__FILE__) . '/../cache/';
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0755, true);
        }
    }

    /**
     * ¿Debe ejecutarse la auditoría programada ahora?
     */
    public static function isDue()
    {
        if (!(int) YujuConfig::get('YUJU_AUDIT_ENABLED', 0)) {
            return false;
        }

        $running = (int) Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'yuju_audit_runs` WHERE `status` = \'running\''
        );
        if ($running > 0) {
            return false;
        }

        $schedule = (string) YujuConfig::get('YUJU_AUDIT_SCHEDULE', 'daily');
        $times = max(1, (int) YujuConfig::get('YUJU_AUDIT_TIMES_PER_PERIOD', 1));
        $lastRun = (string) YujuConfig::get('YUJU_AUDIT_LAST_RUN_AT', '');

        $periodSeconds = self::schedulePeriodSeconds($schedule);
        $interval = (int) max(60, floor($periodSeconds / $times));

        if ($lastRun === '') {
            return true;
        }

        $lastTs = strtotime($lastRun);
        if ($lastTs === false) {
            return true;
        }

        return (time() - $lastTs) >= $interval;
    }

    public static function markScheduledExecuted()
    {
        YujuConfig::set('YUJU_AUDIT_LAST_RUN_AT', date('Y-m-d H:i:s'), 'string');
    }

    /**
     * @param string $schedule
     * @return int
     */
    protected static function schedulePeriodSeconds($schedule)
    {
        switch ($schedule) {
            case 'hourly':
                return 3600;
            case 'weekly':
                return 7 * 86400;
            case 'daily':
            default:
                return 86400;
        }
    }

    /**
     * Inicia un run de auditoría.
     *
     * Fuente: reporte guardado en yuju_product_reports (offer o gral).
     * - options['report_id']: reanaliza un JSON ya descargado
     * - options['apply_fixes']: si false, solo reporta diferencias
     *
     * @param string $trigger scheduled|manual
     * @param string $mode silent|visual
     * @param array|null $fieldOverrides optional keys stock/price/images
     * @param array $options
     *
     * @return array
     */
    public function startRun($trigger = 'manual', $mode = 'silent', $fieldOverrides = null, array $options = [])
    {
        $reportId = isset($options['report_id']) ? (int) $options['report_id'] : 0;
        if ($reportId <= 0) {
            return [
                'success' => false,
                'needs_report' => true,
                'message' => 'Solicite un reporte (ofertas o general) o elija uno guardado para reanalizar.',
            ];
        }

        return $this->startRunFromSavedReport($reportId, $trigger, $mode, $fieldOverrides, $options);
    }

    /**
     * Alias compat: inicia desde cualquier reporte guardado (offer o gral).
     *
     * @param int $reportId
     * @param string $trigger
     * @param string $mode
     * @param array|null $fieldOverrides
     * @param array $options
     *
     * @return array
     */
    public function startRunFromGralReport($reportId, $trigger = 'manual', $mode = 'silent', $fieldOverrides = null, array $options = [])
    {
        return $this->startRunFromSavedReport($reportId, $trigger, $mode, $fieldOverrides, $options);
    }

    /**
     * Inicia auditoría a partir de un reporte ya guardado (products-offer-report o products-gral-report).
     *
     * @param int $reportId
     * @param string $trigger
     * @param string $mode
     * @param array|null $fieldOverrides
     * @param array $options
     *
     * @return array
     */
    /**
     * ID de categoría Yuju de un producto/variación del reporte (id_category; tolera category_id).
     *
     * @return int 0 si no viene
     */
    protected function extractReportCategoryId(array $row)
    {
        foreach (['id_category', 'category_id', 'category'] as $key) {
            if (!isset($row[$key])) {
                continue;
            }
            $v = $row[$key];
            if (is_array($v)) {
                $v = $v['id'] ?? ($v['id_category'] ?? null);
            }
            if (is_scalar($v) && (int) $v > 0) {
                return (int) $v;
            }
        }

        return 0;
    }

    /**
     * Mapea la categoría Yuju a la categoría más profunda (hija más cercana) del producto PS.
     * No pisa mapeos existentes: ni del ID Yuju (aunque esté deshabilitado) ni de la categoría PS.
     *
     * @return bool true si se creó un mapeo nuevo
     */
    protected function mapReportCategoryToProduct($psProductId, $yujuCategoryId)
    {
        static $done = [];
        $psProductId = (int) $psProductId;
        $yujuCategoryId = (int) $yujuCategoryId;
        if ($psProductId <= 0 || $yujuCategoryId <= 0 || isset($done[$yujuCategoryId])) {
            return false;
        }

        $db = Db::getInstance();
        $table = _DB_PREFIX_ . 'yuju_category_mapping';
        try {
            $exists = (int) $db->getValue(
                'SELECT COUNT(*) FROM `' . $table . '` WHERE yuju_category_id = \'' . pSQL((string) $yujuCategoryId) . '\''
            );
            if ($exists > 0) {
                $done[$yujuCategoryId] = true;

                return false;
            }

            $rows = $db->executeS(
                'SELECT c.id_category
                 FROM `' . _DB_PREFIX_ . 'category_product` cp
                 INNER JOIN `' . _DB_PREFIX_ . 'category` c ON c.id_category = cp.id_category
                 WHERE cp.id_product = ' . $psProductId . '
                   AND c.id_category NOT IN (' . (int) Configuration::get('PS_ROOT_CATEGORY') . ',' . (int) Configuration::get('PS_HOME_CATEGORY') . ')
                 ORDER BY c.level_depth DESC,
                          (c.id_category = (SELECT id_category_default FROM `' . _DB_PREFIX_ . 'product` WHERE id_product = ' . $psProductId . ')) DESC,
                          c.id_category DESC'
            );
            foreach ((array) $rows as $row) {
                $psCategoryId = (int) $row['id_category'];
                if ((int) $db->getValue('SELECT COUNT(*) FROM `' . $table . '` WHERE prestashop_category_id = ' . $psCategoryId) > 0) {
                    continue;
                }
                $now = date('Y-m-d H:i:s');
                if ($db->insert('yuju_category_mapping', [
                    'prestashop_category_id' => $psCategoryId,
                    'yuju_category_id' => pSQL((string) $yujuCategoryId),
                    'yuju_category_name' => '',
                    'sync_enabled' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])) {
                    $done[$yujuCategoryId] = true;
                    $this->logger->info('Auditoría: categoría Yuju ' . $yujuCategoryId . ' mapeada a categoría PS ' . $psCategoryId . ' (producto ' . $psProductId . ')');

                    return true;
                }

                return false;
            }
        } catch (Exception $e) {
            $this->logger->warning('No se pudo mapear la categoría Yuju ' . $yujuCategoryId . ': ' . $e->getMessage());
        } catch (Throwable $e) {
            $this->logger->warning('No se pudo mapear la categoría Yuju ' . $yujuCategoryId . ': ' . $e->getMessage());
        }

        return false;
    }

    /**
     * Importa el reporte al índice de estado solo cuando el ID Yuju no existe todavía.
     * Resuelve SKU contra product.reference y product_attribute.reference (variaciones).
     * No modifica filas existentes ni cambia productos de PrestaShop.
     */
    protected function importReportProductsToStatusTable(array $offers)
    {
        $db = Db::getInstance();
        $table = _DB_PREFIX_ . 'yuju_product_status';
        $stats = ['inserted' => 0, 'existing' => 0, 'unmapped' => 0, 'skipped' => 0, 'categories_mapped' => 0];

        $tableExists = $db->executeS("SHOW TABLES LIKE '" . pSQL($table) . "'");
        if (empty($tableExists)) {
            return $stats;
        }

        // Migración defensiva: separar el producto padre de la combinación y eliminar dirección bidireccional.
        try {
            $existingColumns = $db->executeS("SHOW COLUMNS FROM " . bqSQL($table));
            $columnNames = [];
            foreach ((array) $existingColumns as $column) {
                $columnNames[strtolower($column['Field'])] = true;
            }
            if (!isset($columnNames['prestashop_product_attribute_id'])) {
                $db->execute('ALTER TABLE ' . bqSQL($table) . ' ADD COLUMN prestashop_product_attribute_id INT(11) NULL DEFAULT NULL AFTER prestashop_product_id');
            }
            if (!isset($columnNames['parent_yuju_product_id'])) {
                $db->execute('ALTER TABLE ' . bqSQL($table) . ' ADD COLUMN parent_yuju_product_id VARCHAR(255) NULL DEFAULT NULL AFTER yuju_product_id');
            }
            if (isset($columnNames['sync_direction'])) {
                $db->execute('ALTER TABLE ' . bqSQL($table) . ' DROP COLUMN sync_direction');
            }

            // Permitir varias variaciones por producto padre y productos sin mapeo local.
            $columns = $db->executeS("SHOW COLUMNS FROM " . bqSQL($table) . " LIKE 'prestashop_product_id'");
            if (!empty($columns) && strtoupper((string) $columns[0]['Null']) !== 'YES') {
                $db->execute('ALTER TABLE ' . bqSQL($table) . ' MODIFY prestashop_product_id INT(11) NULL');
            }
            $indexes = $db->executeS("SHOW INDEX FROM " . bqSQL($table) . " WHERE Key_name = 'unique_prestashop_product'");
            if (!empty($indexes)) {
                $db->execute('ALTER TABLE ' . bqSQL($table) . ' DROP INDEX unique_prestashop_product');
            }
        } catch (Exception $e) {
            $this->logger->warning('No se pudo preparar yuju_product_status para variaciones: ' . $e->getMessage());
        } catch (Throwable $e) {
            $this->logger->warning('No se pudo preparar yuju_product_status para variaciones: ' . $e->getMessage());
        }

        foreach ($offers as $offer) {
            if (!is_array($offer)) {
                $stats['skipped']++;
                continue;
            }
            $yujuId = $offer['id'] ?? ($offer['id_product'] ?? null);
            $yujuId = is_scalar($yujuId) ? trim((string) $yujuId) : '';
            if ($yujuId === '') {
                $stats['skipped']++;
                continue;
            }

            // Db::getValue() agrega LIMIT 1 automáticamente; no incluirlo en el SQL.
            $existingRow = $db->getRow(
                "SELECT id, prestashop_product_id FROM " . bqSQL($table) . " WHERE yuju_product_id = '" . pSQL($yujuId) . "'"
            );
            if ($existingRow) {
                $stats['existing']++;
                // Producto ya vinculado: asegurar igualmente el mapeo de su categoría.
                if (!empty($existingRow['prestashop_product_id'])
                    && $this->mapReportCategoryToProduct((int) $existingRow['prestashop_product_id'], $this->extractReportCategoryId($offer))) {
                    $stats['categories_mapped']++;
                }
                continue;
            }

            $sku = trim((string) ($offer['sku'] ?? ($offer['sku_simple'] ?? '')));
            $skuCandidates = array_values(array_unique(array_filter([
                $sku,
                trim((string) ($offer['sku_simple'] ?? '')),
            ], static function ($value) {
                return $value !== '';
            })));
            $psProductId = null;
            $psProductAttributeId = null;

            // Priorizar siempre las referencias de combinación; después buscar productos simples.
            foreach ($skuCandidates as $candidateSku) {
                $attribute = $db->getRow(
                    "SELECT id_product, id_product_attribute FROM " . _DB_PREFIX_ . "product_attribute WHERE TRIM(reference) = '" . pSQL($candidateSku) . "' ORDER BY id_product_attribute ASC"
                );
                if (!empty($attribute)) {
                    $psProductId = (int) $attribute['id_product'];
                    $psProductAttributeId = (int) $attribute['id_product_attribute'];
                    break;
                }
            }
            if ($psProductId === null) {
                foreach ($skuCandidates as $candidateSku) {
                    $productId = (int) $db->getValue(
                        "SELECT id_product FROM " . _DB_PREFIX_ . "product WHERE TRIM(reference) = '" . pSQL($candidateSku) . "' ORDER BY id_product ASC"
                    );
                    if ($productId > 0) {
                        $psProductId = $productId;
                        break;
                    }
                }
            }

            $now = date('Y-m-d H:i:s');
            $data = [
                'prestashop_product_id' => $psProductId,
                'prestashop_product_attribute_id' => $psProductAttributeId,
                'yuju_product_id' => pSQL($yujuId),
                'parent_yuju_product_id' => isset($offer['parent_id']) && is_scalar($offer['parent_id']) ? pSQL((string) $offer['parent_id']) : null,
                'sync_status' => 'synced',
                'last_sync_at' => null,
                'last_sync_data' => pSQL(json_encode([
                    'source' => 'audit_report',
                    'sku' => $sku !== '' ? $sku : null,
                    'name' => (string) ($offer['name'] ?? ''),
                    'parent_yuju_id' => isset($offer['parent_id']) ? (string) $offer['parent_id'] : null,
                    'prestashop_product_attribute_id' => $psProductAttributeId,
                ], JSON_UNESCAPED_UNICODE)),
                'last_error' => null,
                'error_count' => 0,
                'sync_enabled' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($db->insert('yuju_product_status', $data, true)) {
                $stats['inserted']++;
                if ($psProductId === null) {
                    $stats['unmapped']++;
                } elseif ($this->mapReportCategoryToProduct($psProductId, $this->extractReportCategoryId($offer))) {
                    $stats['categories_mapped']++;
                }
            } else {
                // Si ya existía o falló una restricción, nunca sobrescribir la fila existente.
                $stats['skipped']++;
            }
        }

        return $stats;
    }

    public function startRunFromSavedReport($reportId, $trigger = 'manual', $mode = 'silent', $fieldOverrides = null, array $options = [])
    {
        $auditStock = $fieldOverrides !== null
            ? (!empty($fieldOverrides['stock']) ? 1 : 0)
            : (int) YujuConfig::get('YUJU_AUDIT_STOCK', 1);
        $auditPrice = $fieldOverrides !== null
            ? (!empty($fieldOverrides['price']) ? 1 : 0)
            : (int) YujuConfig::get('YUJU_AUDIT_PRICE', 1);
        $auditImages = $fieldOverrides !== null
            ? (!empty($fieldOverrides['images']) ? 1 : 0)
            : (int) YujuConfig::get('YUJU_AUDIT_IMAGES', 0);

        $lookup = new YujuProductGralReport();
        $reportMeta = $lookup->getReport((int) $reportId);
        if (!$reportMeta) {
            return ['success' => false, 'message' => 'Reporte #' . (int) $reportId . ' no encontrado.'];
        }

        $reportType = (string) ($reportMeta['report_type'] ?? 'gral');
        // Ofertas no traen imágenes: si reanalizan un offer con “Imágenes”, se ignora
        if ($reportType === YujuProductOfferReport::REPORT_TYPE) {
            $auditImages = 0;
        }

        if (!$auditStock && !$auditPrice && !$auditImages) {
            return [
                'success' => false,
                'message' => 'Debe habilitar al menos un campo a auditar (stock, precio o imágenes).',
            ];
        }

        $applyFixes = !empty($options['apply_fixes']);
        if ($reportType === YujuProductOfferReport::REPORT_TYPE) {
            $loaded = $this->loadProductsFromOfferReport((int) $reportId);
            $source = 'products-offer-report';
        } else {
            $loaded = $this->loadProductsFromGralReport((int) $reportId);
            $source = 'products-gral-report';
        }

        if (empty($loaded['success'])) {
            return [
                'success' => false,
                'message' => $loaded['message'] ?? 'No se pudo leer el reporte.',
            ];
        }

        $offers = $loaded['offers'];
        // Registrar los productos y variaciones del reporte sin modificar registros existentes.
        $statusImport = $this->importReportProductsToStatusTable($offers);
        $total = count($offers);
        $report = $loaded['report'];

        $now = date('Y-m-d H:i:s');
        $insert = [
            'trigger' => pSQL(in_array($trigger, ['scheduled', 'manual'], true) ? $trigger : 'manual'),
            'mode' => pSQL(in_array($mode, ['silent', 'visual'], true) ? $mode : 'silent'),
            'audit_stock' => (int) $auditStock,
            'audit_price' => (int) $auditPrice,
            'audit_images' => (int) $auditImages,
            'status' => 'running',
            'total' => (int) $total,
            'processed' => 0,
            'matched' => 0,
            'diff_found' => 0,
            'fixed' => 0,
            'errors' => 0,
            'not_found' => 0,
            'started_at' => pSQL($now),
            'summary_json' => pSQL(json_encode([
                'source' => $source,
                'report_type' => $reportType,
                'report_id' => (int) $reportId,
                'id_task' => $report['id_task'] ?? null,
                'apply_fixes' => $applyFixes ? 1 : 0,
                'reanalyze' => !empty($options['reanalyze']) ? 1 : 0,
                'products_in_report' => (int) ($report['products_count'] ?? $total),
            ], JSON_UNESCAPED_UNICODE)),
            'created_at' => pSQL($now),
            'updated_at' => pSQL($now),
        ];

        // Reutilizar la misma ejecución para el mismo reporte y tipo de auditoría.
        // Así, reanalizar un reporte actualiza sus detalles en lugar de crear miles de filas
        // nuevas en cada intento. Solo se reutilizan ejecuciones ya terminadas.
        $reportIdNeedle = '"report_id":' . (int) $reportId . ',';
        $reportTypeNeedle = '"report_type":"' . pSQL($reportType) . '"';
        $existingRun = Db::getInstance()->getRow(
            'SELECT id FROM `' . _DB_PREFIX_ . 'yuju_audit_runs`
             WHERE status IN (\'completed\', \'failed\')
               AND summary_json LIKE \'%' . pSQL($reportIdNeedle) . '%\'
               AND summary_json LIKE \'%' . pSQL($reportTypeNeedle) . '%\'
             ORDER BY id DESC'
        );

        if (!empty($existingRun['id'])) {
            $runId = (int) $existingRun['id'];
            if (!Db::getInstance()->update('yuju_audit_runs', $insert, 'id = ' . $runId)) {
                return [
                    'success' => false,
                    'message' => 'No se pudo actualizar la auditoría existente del reporte.',
                ];
            }
            $this->logger->info('Reutilizando auditoría existente para reanalizar reporte', [
                'run_id' => $runId,
                'report_id' => (int) $reportId,
                'report_type' => $reportType,
            ]);
        } else {
            if (!Db::getInstance()->insert('yuju_audit_runs', $insert)) {
                return [
                    'success' => false,
                    'message' => 'No se pudo crear el registro de auditoría.',
                ];
            }
            $runId = (int) Db::getInstance()->Insert_ID();
        }
        $this->writeRunOffersJsonl($runId, $offers, [
            'apply_fixes' => $applyFixes,
            'report_id' => (int) $reportId,
            'report_type' => $reportType,
        ]);

        $this->logger->info('Auditoría iniciada desde ' . $source, [
            'run_id' => $runId,
            'report_id' => (int) $reportId,
            'report_type' => $reportType,
            'total' => $total,
            'apply_fixes' => $applyFixes,
        ]);

        return [
            'success' => true,
            'run_id' => $runId,
            'total' => $total,
            'report_id' => (int) $reportId,
            'id_task' => $report['id_task'] ?? null,
            'apply_fixes' => $applyFixes,
            'source' => $source,
            'report_type' => $reportType,
            'reanalyze' => !empty($options['reanalyze']),
        ];
    }

    /**
     * Lee JSONL de un products-offer-report (1 oferta plana por línea).
     *
     * @param int $reportId
     *
     * @return array
     */
    public function loadProductsFromOfferReport($reportId)
    {
        $service = new YujuProductOfferReport();
        $report = $service->getReport((int) $reportId);
        if (!$report) {
            return ['success' => false, 'message' => 'Reporte #' . (int) $reportId . ' no encontrado.'];
        }
        if (($report['report_type'] ?? '') !== YujuProductOfferReport::REPORT_TYPE) {
            return ['success' => false, 'message' => 'El reporte #' . (int) $reportId . ' no es de tipo offer.'];
        }
        if ($report['status'] !== 'completed') {
            return [
                'success' => false,
                'message' => 'El reporte #' . (int) $reportId . ' aún no está completado (estado: ' . $report['status'] . ').',
                'report' => $report,
            ];
        }
        if (empty($report['file_path']) || !is_readable($report['file_path'])) {
            return ['success' => false, 'message' => 'Archivo JSONL del reporte de ofertas no disponible en disco.'];
        }

        $offers = [];
        $fh = fopen($report['file_path'], 'r');
        if (!$fh) {
            return ['success' => false, 'message' => 'No se pudo abrir el JSONL de ofertas.'];
        }

        while (($line = fgets($fh)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (!is_array($row)) {
                continue;
            }
            $offers[] = [
                'id' => $row['id'] ?? ($row['id_product'] ?? null),
                'sku' => $row['sku'] ?? ($row['sku_simple'] ?? null),
                'sku_simple' => $row['sku_simple'] ?? null,
                'parent_id' => $row['parent_id'] ?? ($row['id_parent'] ?? null),
                'stock' => isset($row['stock']) ? (int) $row['stock'] : null,
                'price' => isset($row['price']) ? (float) $row['price'] : null,
                'name' => isset($row['name']) ? (string) $row['name'] : '',
                'images' => [],
            ];
        }
        fclose($fh);

        if (empty($offers)) {
            return ['success' => false, 'message' => 'El reporte de ofertas no contiene filas.', 'report' => $report];
        }

        return ['success' => true, 'offers' => $offers, 'report' => $report];
    }

    /**
     * Lee JSONL de un reporte gral y lo aplana a filas comparables (sku/stock/price/images).
     *
     * @param int $reportId
     *
     * @return array
     */
    public function loadProductsFromGralReport($reportId)
    {
        $service = new YujuProductGralReport();
        $report = $service->getReport((int) $reportId);
        if (!$report) {
            return ['success' => false, 'message' => 'Reporte #' . (int) $reportId . ' no encontrado.'];
        }
        if ($report['status'] !== 'completed') {
            return [
                'success' => false,
                'message' => 'El reporte #' . (int) $reportId . ' aún no está completado (estado: ' . $report['status'] . ').',
                'report' => $report,
            ];
        }
        if (empty($report['file_path']) || !is_readable($report['file_path'])) {
            return ['success' => false, 'message' => 'Archivo JSONL del reporte no disponible en disco.'];
        }

        $offers = [];
        $fh = fopen($report['file_path'], 'r');
        if (!$fh) {
            return ['success' => false, 'message' => 'No se pudo abrir el JSONL.'];
        }

        while (($line = fgets($fh)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $product = json_decode($line, true);
            if (!is_array($product)) {
                continue;
            }
            foreach ($this->flattenGralProduct($product) as $row) {
                $offers[] = $row;
            }
        }
        fclose($fh);

        if (empty($offers)) {
            return ['success' => false, 'message' => 'El JSONL no contiene productos útiles para comparar.'];
        }

        return [
            'success' => true,
            'offers' => $offers,
            'report' => $report,
        ];
    }

    /**
     * Convierte un producto (y variaciones) del gral-report en filas estilo oferta.
     *
     * @param array $product
     *
     * @return array[]
     */
    protected function flattenGralProduct(array $product)
    {
        $parentImages = [];
        if (!empty($product['images']) && is_array($product['images'])) {
            $parentImages = $product['images'];
        }

        $rows = [];
        $variations = (!empty($product['variations']) && is_array($product['variations']))
            ? $product['variations']
            : [];

        if (!empty($variations)) {
            foreach ($variations as $var) {
                if (!is_array($var)) {
                    continue;
                }
                $rows[] = [
                    'id' => $var['id'] ?? ($product['id'] ?? null),
                    'id_product' => $product['id'] ?? null,
                    'parent_id' => $product['id'] ?? null,
                    'sku' => $var['sku'] ?? ($var['sku_simple'] ?? ($product['sku'] ?? null)),
                    'sku_simple' => $var['sku_simple'] ?? ($product['sku_simple'] ?? null),
                    'stock' => isset($var['stock']) ? $var['stock'] : ($product['stock'] ?? 0),
                    'price' => isset($var['price']) ? $var['price'] : ($product['price'] ?? 0),
                    'images' => !empty($var['images']) && is_array($var['images']) ? $var['images'] : $parentImages,
                    'name' => $product['name'] ?? '',
                    'id_category' => $this->extractReportCategoryId($var) ?: $this->extractReportCategoryId($product),
                ];
            }

            return $rows;
        }

        $rows[] = [
            'id' => $product['id'] ?? ($product['id_product'] ?? null),
            'id_product' => $product['id'] ?? null,
            'sku' => $product['sku'] ?? ($product['sku_simple'] ?? null),
            'sku_simple' => $product['sku_simple'] ?? null,
            'stock' => $product['stock'] ?? 0,
            'price' => $product['price'] ?? 0,
            'images' => $parentImages,
            'name' => $product['name'] ?? '',
            'id_category' => $this->extractReportCategoryId($product),
        ];

        return $rows;
    }

    /**
     * Procesa un chunk de ofertas del run.
     *
     * @param int $runId
     * @param int $limit
     * @return array
     */
    public function processChunk($runId, $limit = null)
    {
        $runId = (int) $runId;
        $tRequest = microtime(true);
        $budget = max(5, (int) YujuConfig::get('YUJU_AUDIT_REQUEST_BUDGET', 25));

        // Reanálisis / solo comparación local: sin API → presupuesto y lotes más grandes
        $metaPeek = $this->readRunMeta($runId);
        $applyFixesPeek = !empty($metaPeek['apply_fixes']);
        if (!$applyFixesPeek) {
            $budget = max($budget, 55);
            if ($limit === null) {
                $limit = 500;
            }
        }

        $allRows = [];
        $timingAgg = [
            'compare_ms' => 0,
            'mass_ms' => 0,
            'put_ms' => 0,
            'db_ms' => 0,
            'offers_mass' => 0,
            'puts' => 0,
            'inner_chunks' => 0,
        ];
        $last = null;

        do {
            $last = $this->processChunkInner($runId, $limit);
            if (empty($last['success'])) {
                return $last;
            }
            if (!empty($last['rows']) && is_array($last['rows'])) {
                $allRows = array_merge($allRows, $last['rows']);
            }
            if (!empty($last['timing']) && is_array($last['timing'])) {
                foreach (['compare_ms', 'mass_ms', 'put_ms', 'db_ms'] as $k) {
                    $timingAgg[$k] += (int) ($last['timing'][$k] ?? 0);
                }
                $timingAgg['offers_mass'] += (int) ($last['timing']['offers_mass'] ?? 0);
                $timingAgg['puts'] += (int) ($last['timing']['puts'] ?? 0);
                $timingAgg['inner_chunks']++;
            }
            if (!empty($last['finished']) || !empty($last['paused'])) {
                break;
            }
            // Con presupuesto residual, seguir en la misma petición AJAX (menos bootstrap PS)
        } while ((microtime(true) - $tRequest) < $budget);

        $timingAgg['request_ms'] = (int) round((microtime(true) - $tRequest) * 1000);
        $last['rows'] = $allRows;
        $last['timing'] = $timingAgg;
        if (isset($last['chunk']) && is_array($last['chunk'])) {
            $last['chunk']['size'] = count($allRows);
        }

        return $last;
    }

    /**
     * Procesa un solo lote del JSONL (comparación local + correcciones batch).
     *
     * @param int $runId
     * @param int|null $limit
     *
     * @return array
     */
    protected function processChunkInner($runId, $limit = null)
    {
        $runId = (int) $runId;
        $run = $this->getRun($runId);
        if (!$run) {
            return ['success' => false, 'message' => 'Run no encontrado.'];
        }
        if (in_array($run['status'], ['completed', 'failed', 'cancelled'], true)) {
            return [
                'success' => true,
                'finished' => true,
                'progress' => $this->getProgress($runId),
                'rows' => [],
            ];
        }
        if ($run['status'] === 'paused') {
            return [
                'success' => true,
                'paused' => true,
                'finished' => false,
                'progress' => $this->getProgress($runId),
                'rows' => [],
            ];
        }

        $meta = $this->readRunMeta($runId);
        if ($meta === null) {
            $this->failRun($runId, 'Archivo de ofertas del run no disponible.');
            return ['success' => false, 'message' => 'Archivo de ofertas del run no disponible.'];
        }
        $applyFixes = !empty($meta['apply_fixes']);

        if ($limit === null) {
            $limit = (int) YujuConfig::get('YUJU_AUDIT_CHUNK_SIZE', $applyFixes ? 200 : 500);
        }
        // Sin correcciones API se puede procesar lotes mayores en memoria
        $limit = max(1, min($applyFixes ? 400 : 800, (int) $limit));

        $offset = (int) $run['processed'];
        $t0 = microtime(true);
        $read = $this->readOffersSlice($runId, $offset, $limit, $meta);
        if ($read === null || !isset($read['slice'])) {
            $this->failRun($runId, 'No se pudo leer el JSONL del run.');
            return ['success' => false, 'message' => 'No se pudo leer el JSONL del run.'];
        }
        $slice = $read['slice'];
        if (isset($read['cursor_byte'])) {
            $meta['cursor_byte'] = (int) $read['cursor_byte'];
            $meta['cursor_line'] = $offset + count($slice);
            @file_put_contents($this->getRunMetaPath($runId), json_encode($meta, JSON_UNESCAPED_UNICODE));
        }

        if (empty($slice)) {
            $now = date('Y-m-d H:i:s');
            Db::getInstance()->update('yuju_audit_runs', [
                'status' => 'completed',
                'finished_at' => pSQL($now),
                'duration_seconds' => (int) $this->computeDurationSeconds($run['started_at'], $now, $run),
                'updated_at' => pSQL($now),
            ], 'id = ' . (int) $runId);
            YujuConfig::set('YUJU_AUDIT_LAST_RUN_AT', $now, 'string');
            $this->cleanupRunOffers($runId);

            return [
                'success' => true,
                'finished' => true,
                'paused' => false,
                'progress' => $this->getProgress($runId),
                'rows' => [],
                'chunk' => ['size' => 0, 'diffs' => 0],
            ];
        }

        $counters = [
            'matched' => (int) $run['matched'],
            'diff_found' => (int) $run['diff_found'],
            'fixed' => (int) $run['fixed'],
            'errors' => (int) $run['errors'],
            'not_found' => (int) $run['not_found'],
        ];

        $auditStock = (int) $run['audit_stock'];
        $auditPrice = (int) $run['audit_price'];
        $auditImages = (int) $run['audit_images'];
        $idLang = (int) Configuration::get('PS_LANG_DEFAULT');
        $idShop = (int) Context::getContext()->shop->id;

        $ctx = $this->preloadProductContext($slice, $idLang, $idShop);
        $pendingDetails = [];
        $massOffers = []; // sku => ['sku','stock?','price?']
        $individualPuts = []; // index => ['yuju_id'=>, 'payload'=>]
        $diffCount = 0;

        foreach ($slice as $offer) {
            $detail = $this->auditSingleOfferFast(
                $offer,
                $auditStock,
                $auditPrice,
                $auditImages,
                $idLang,
                $applyFixes,
                $ctx
            );
            $detail['id_audit_run'] = $runId;

            // Separar correcciones: stock/precio → masivo; imágenes → PUT individual
            if ($applyFixes && !empty($detail['_fix_payload']) && is_array($detail['_fix_payload'])) {
                $payload = $detail['_fix_payload'];
                $yujuId = $detail['yuju_product_id'] ?? null;
                $hasImages = !empty($payload['images']);
                $hasOffer = isset($payload['stock']) || isset($payload['price']);

                if ($hasImages && $yujuId) {
                    $individualPuts[count($pendingDetails)] = [
                        'yuju_id' => $yujuId,
                        'payload' => $payload,
                    ];
                } elseif ($hasOffer && !empty($detail['sku'])) {
                    $row = ['sku' => (string) $detail['sku']];
                    if (isset($payload['stock'])) {
                        $row['stock'] = (int) $payload['stock'];
                    }
                    if (isset($payload['price'])) {
                        $row['price'] = (float) $payload['price'];
                    }
                    if ($yujuId) {
                        $row['_yuju_id'] = (string) $yujuId;
                    }
                    $massOffers[(string) $detail['sku']] = $row;
                    $detail['_mass_sku'] = (string) $detail['sku'];
                } elseif ($yujuId && !empty($payload)) {
                    $individualPuts[count($pendingDetails)] = [
                        'yuju_id' => $yujuId,
                        'payload' => $payload,
                    ];
                }
            }
            unset($detail['_fix_payload']);
            if (!empty($detail['price_update_blocked'])) {
                $this->appendPriceSecurityNote($detail);
            }

            $pendingDetails[] = $detail;
        }
        $compareMs = (int) round((microtime(true) - $t0) * 1000);

        $massMs = 0;
        $putMs = 0;
        $offersMassCount = count($massOffers);
        $putsCount = count($individualPuts);

        if ($applyFixes && !empty($massOffers)) {
            $tMass = microtime(true);
            $massPayload = [];
            foreach ($massOffers as $row) {
                $clean = ['sku' => $row['sku']];
                if (isset($row['stock'])) {
                    $clean['stock'] = $row['stock'];
                }
                if (isset($row['price'])) {
                    $clean['price'] = $row['price'];
                }
                if (isset($row['_yuju_id'])) {
                    $clean['_yuju_id'] = $row['_yuju_id'];
                }
                $massPayload[] = $clean;
            }
            $massResult = $this->applyMassOfferFixes($massPayload);
            $massMs = (int) round((microtime(true) - $tMass) * 1000);
            $skuOk = $massResult['sku_ok'] ?? [];
            $skuErr = $massResult['sku_err'] ?? [];
            $globalErr = !empty($massResult['error']) ? (string) $massResult['error'] : null;

            foreach ($pendingDetails as &$detail) {
                if (empty($detail['_mass_sku'])) {
                    continue;
                }
                $sku = (string) $detail['_mass_sku'];
                unset($detail['_mass_sku']);
                if (isset($skuErr[$sku])) {
                    $detail['result'] = 'diff_error';
                    $detail['message'] = 'Error masivo Yuju: ' . $skuErr[$sku];
                    $detail['error_detail'] = ['type' => 'mass_offer', 'message' => $skuErr[$sku]];
                    $this->appendPriceSecurityNote($detail);
                    continue;
                }
                if (isset($skuOk[$sku]) || (!empty($massResult['success']) && empty($globalErr))) {
                    $detail['result'] = 'diff_fixed';
                    $fields = [];
                    if (isset($massOffers[$sku]['stock'])) {
                        $fields[] = 'stock';
                    }
                    if (isset($massOffers[$sku]['price'])) {
                        $fields[] = 'price';
                    }
                    $detail['message'] = 'Corregido en Yuju (masivo): ' . implode(', ', $fields);
                    $this->appendPriceSecurityNote($detail);
                    continue;
                }
                $detail['result'] = 'diff_error';
                $detail['message'] = 'Error masivo Yuju: ' . ($globalErr ?: 'respuesta incompleta');
                $detail['error_detail'] = ['type' => 'mass_offer', 'message' => $globalErr ?: 'respuesta incompleta'];
                $this->appendPriceSecurityNote($detail);
            }
            unset($detail);
        } else {
            foreach ($pendingDetails as &$detail) {
                unset($detail['_mass_sku']);
            }
            unset($detail);
        }

        if ($applyFixes && !empty($individualPuts)) {
            $tPut = microtime(true);
            foreach ($individualPuts as $idx => $put) {
                $response = $this->api->updateProduct($put['yuju_id'], $put['payload']);
                if (!isset($pendingDetails[$idx])) {
                    continue;
                }
                $detail = &$pendingDetails[$idx];
                $diffs = [];
                if (!empty($detail['diffs_json'])) {
                    $decoded = json_decode($detail['diffs_json'], true);
                    if (is_array($decoded)) {
                        $diffs = $decoded;
                    }
                }
                $fields = array_values(array_filter(array_map(static function ($d) {
                    return is_array($d) && isset($d['field']) ? $d['field'] : null;
                }, $diffs)));

                if (!empty($response['success'])) {
                    $detail['result'] = 'diff_fixed';
                    $detail['message'] = 'Corregido en Yuju: ' . implode(', ', $fields);
                    $this->appendPriceSecurityNote($detail);
                } else {
                    $detail['result'] = 'diff_error';
                    $msg = $response['message'] ?? ('HTTP ' . ($response['http_code'] ?? '?'));
                    $detail['message'] = 'Error al corregir en Yuju: ' . $msg;
                    $this->appendPriceSecurityNote($detail);
                    $detail['error_detail'] = [
                        'type' => 'yuju_api',
                        'http_code' => $response['http_code'] ?? null,
                        'message' => $msg,
                        'response' => $response['data'] ?? ($response['raw'] ?? $response),
                        'payload' => $put['payload'],
                        'yuju_product_id' => $put['yuju_id'],
                    ];
                    $diffs[] = ['_error' => $detail['error_detail']];
                    $detail['diffs_json'] = json_encode($diffs, JSON_UNESCAPED_UNICODE);
                }
                unset($detail);
            }
            $putMs = (int) round((microtime(true) - $tPut) * 1000);
        }

        $uiRows = [];
        foreach ($pendingDetails as $detail) {
            $result = $detail['result'];
            if ($result === 'matched') {
                $counters['matched']++;
            } elseif ($result === 'not_found') {
                $counters['not_found']++;
            } elseif ($result === 'diff_fixed') {
                $counters['diff_found']++;
                $counters['fixed']++;
                ++$diffCount;
            } elseif ($result === 'diff_found') {
                $counters['diff_found']++;
                ++$diffCount;
            } else {
                $counters['diff_found']++;
                $counters['errors']++;
                ++$diffCount;
            }
            // No streamer filas "matched" al navegador (JSON/DOM enorme). KPI + export usan BD.
            if ($result !== 'matched') {
                $uiRows[] = $this->formatRowForUi($detail);
            }
        }

        $tDb = microtime(true);
        $this->insertDetailsBatch($pendingDetails);

        $processed = $offset + count($slice);
        $total = (int) $run['total'];
        $finished = $processed >= $total;
        $now = date('Y-m-d H:i:s');
        $duration = $this->computeDurationSeconds($run['started_at'], $now, $run);

        $update = [
            'processed' => (int) $processed,
            'matched' => (int) $counters['matched'],
            'diff_found' => (int) $counters['diff_found'],
            'fixed' => (int) $counters['fixed'],
            'errors' => (int) $counters['errors'],
            'not_found' => (int) $counters['not_found'],
            'updated_at' => pSQL($now),
            'duration_seconds' => (int) $duration,
        ];

        if ($finished) {
            $update['status'] = 'completed';
            $update['finished_at'] = pSQL($now);
            YujuConfig::set('YUJU_AUDIT_LAST_RUN_AT', $now, 'string');
            $this->cleanupRunOffers($runId);
        }

        Db::getInstance()->update('yuju_audit_runs', $update, 'id = ' . (int) $runId);
        $dbMs = (int) round((microtime(true) - $tDb) * 1000);

        return [
            'success' => true,
            'finished' => $finished,
            'paused' => false,
            'progress' => $this->getProgress($runId),
            'rows' => $uiRows,
            'chunk' => [
                'size' => count($slice),
                'diffs' => $diffCount,
            ],
            'timing' => [
                'compare_ms' => $compareMs,
                'mass_ms' => $massMs,
                'put_ms' => $putMs,
                'db_ms' => $dbMs,
                'offers_mass' => $offersMassCount,
                'puts' => $putsCount,
            ],
        ];
    }

    /**
     * Envía correcciones stock/precio por POST /products-offer y espera cierre de tarea.
     *
     * @param array $offers
     *
     * @return array{success:bool,sku_ok:array,sku_err:array,error:?string}
     */
    protected function applyMassOfferFixes(array $offers)
    {
        $empty = ['success' => false, 'sku_ok' => [], 'sku_err' => [], 'error' => null];
        if (empty($offers)) {
            $empty['success'] = true;

            return $empty;
        }

        $submit = $this->api->massUpdateOffers($offers);
        if (!empty($submit['rejected']) && !empty($submit['current_id_task'])) {
            // Esperar a que termine la tarea en curso y reintentar una vez
            $this->waitMassOfferTask((string) $submit['current_id_task'], 90);
            $submit = $this->api->massUpdateOffers($offers);
        }

        if (empty($submit['success'])) {
            // Fallback: PUT individual (más lento, pero no deja sin corregir)
            $this->logger->warning('Mass offer update falló, fallback a PUT individual', [
                'message' => $submit['message'] ?? 'unknown',
                'count' => count($offers),
            ]);

            return $this->fallbackIndividualOfferPuts($offers);
        }

        $idTask = $submit['id_task'] ?? null;
        if (!$idTask) {
            // SKIPPED o aceptado sin task
            if (($submit['data']['status'] ?? '') === 'SKIPPED') {
                return ['success' => true, 'sku_ok' => [], 'sku_err' => [], 'error' => null];
            }
            // Sin id_task pero CREATED raro: marcar OK optimista
            $ok = [];
            foreach ($offers as $o) {
                if (!empty($o['sku'])) {
                    $ok[(string) $o['sku']] = true;
                }
            }

            return ['success' => true, 'sku_ok' => $ok, 'sku_err' => [], 'error' => null];
        }

        $status = $this->waitMassOfferTask((string) $idTask, 120);
        if (empty($status['success'])) {
            return [
                'success' => false,
                'sku_ok' => [],
                'sku_err' => [],
                'error' => $status['message'] ?? 'Timeout esperando products-offer',
            ];
        }

        $data = $status['data'] ?? [];
        $taskStatus = strtoupper((string) ($data['status'] ?? ''));
        $skuOk = [];
        $skuErr = [];

        if (!empty($data['details']) && is_array($data['details'])) {
            foreach ($data['details'] as $row) {
                if (empty($row['sku'])) {
                    continue;
                }
                $sku = (string) $row['sku'];
                $errs = [];
                if (!empty($row['errors']) && is_array($row['errors'])) {
                    $errs = $row['errors'];
                }
                if (!empty($errs)) {
                    $skuErr[$sku] = implode('; ', array_map('strval', $errs));
                } else {
                    $skuOk[$sku] = true;
                }
            }
        }

        // SKUs sin mención en details → éxito si tarea COMPLETED
        if (in_array($taskStatus, ['COMPLETED', 'COMPLETE', 'DONE', 'SUCCESS'], true) || ($data['errors'] ?? 0) == 0) {
            foreach ($offers as $o) {
                if (empty($o['sku'])) {
                    continue;
                }
                $sku = (string) $o['sku'];
                if (!isset($skuErr[$sku])) {
                    $skuOk[$sku] = true;
                }
            }
        }

        return [
            'success' => empty($skuErr) || !empty($skuOk),
            'sku_ok' => $skuOk,
            'sku_err' => $skuErr,
            'error' => null,
            'id_task' => $idTask,
            'task_status' => $taskStatus,
        ];
    }

    /**
     * @param string $idTask
     * @param int $maxSeconds
     *
     * @return array
     */
    protected function waitMassOfferTask($idTask, $maxSeconds = 120)
    {
        $deadline = time() + max(5, (int) $maxSeconds);
        $last = null;
        while (time() <= $deadline) {
            $last = $this->api->getMassUpdateOffersStatus($idTask);
            if (empty($last['success'])) {
                usleep(1500000);
                continue;
            }
            $st = strtoupper((string) ($last['data']['status'] ?? ''));
            if (in_array($st, ['COMPLETED', 'COMPLETE', 'DONE', 'SUCCESS', 'FAILED', 'ERROR', 'REJECTED'], true)) {
                if (in_array($st, ['FAILED', 'ERROR', 'REJECTED'], true)) {
                    return [
                        'success' => false,
                        'message' => 'Tarea products-offer: ' . $st,
                        'data' => $last['data'] ?? null,
                    ];
                }

                return $last;
            }
            usleep(1500000);
        }

        return [
            'success' => false,
            'message' => 'Timeout esperando products-offer/' . $idTask,
            'data' => $last['data'] ?? null,
        ];
    }

    /**
     * Fallback lento: un PUT por SKU (solo stock/precio).
     *
     * @param array $offers
     *
     * @return array
     */
    protected function fallbackIndividualOfferPuts(array $offers)
    {
        $skuOk = [];
        $skuErr = [];
        foreach ($offers as $o) {
            if (empty($o['sku'])) {
                continue;
            }
            $sku = (string) $o['sku'];
            $yujuId = !empty($o['_yuju_id']) ? (string) $o['_yuju_id'] : null;
            if (!$yujuId) {
                $yujuId = Db::getInstance()->getValue(
                    'SELECT yuju_product_id FROM `' . _DB_PREFIX_ . 'yuju_product_status` yps
                     INNER JOIN `' . _DB_PREFIX_ . 'product` p ON p.id_product = yps.prestashop_product_id
                     WHERE p.reference = \'' . pSQL($sku) . '\' AND yps.yuju_product_id IS NOT NULL AND yps.yuju_product_id != \'\''
                );
            }
            if (!$yujuId) {
                $skuErr[$sku] = 'Sin ID Yuju para fallback PUT';
                continue;
            }
            $payload = [];
            if (isset($o['stock'])) {
                $payload['stock'] = (int) $o['stock'];
            }
            if (isset($o['price'])) {
                $payload['price'] = (float) $o['price'];
            }
            $resp = $this->api->updateProduct($yujuId, $payload);
            if (!empty($resp['success'])) {
                $skuOk[$sku] = true;
            } else {
                $skuErr[$sku] = $resp['message'] ?? ('HTTP ' . ($resp['http_code'] ?? '?'));
            }
        }

        return [
            'success' => !empty($skuOk),
            'sku_ok' => $skuOk,
            'sku_err' => $skuErr,
            'error' => empty($skuOk) ? 'Fallback PUT falló para todos' : null,
        ];
    }

    /**
     * Pausa un run en curso.
     *
     * @param int $runId
     *
     * @return array
     */
    public function pauseRun($runId)
    {
        $run = $this->getRun((int) $runId);
        if (!$run) {
            return ['success' => false, 'message' => 'Run no encontrado.'];
        }
        if ($run['status'] !== 'running') {
            return ['success' => false, 'message' => 'Solo se pueden pausar auditorías en ejecución.'];
        }

        $summary = [];
        if (!empty($run['summary_json'])) {
            $decoded = json_decode($run['summary_json'], true);
            if (is_array($decoded)) {
                $summary = $decoded;
            }
        }
        $summary['paused_at'] = date('Y-m-d H:i:s');
        $summary['pause_accum'] = (int) ($summary['pause_accum'] ?? 0);

        Db::getInstance()->update('yuju_audit_runs', [
            'status' => 'paused',
            'summary_json' => pSQL(json_encode($summary, JSON_UNESCAPED_UNICODE), true),
            'duration_seconds' => (int) $this->computeDurationSeconds($run['started_at'], date('Y-m-d H:i:s'), $run),
            'updated_at' => pSQL(date('Y-m-d H:i:s')),
        ], 'id = ' . (int) $runId);

        return ['success' => true, 'progress' => $this->getProgress((int) $runId)];
    }

    /**
     * Reanuda un run pausado.
     *
     * @param int $runId
     *
     * @return array
     */
    public function resumeRun($runId)
    {
        $run = $this->getRun((int) $runId);
        if (!$run) {
            return ['success' => false, 'message' => 'Run no encontrado.'];
        }
        if ($run['status'] !== 'paused') {
            return ['success' => false, 'message' => 'La auditoría no está pausada.'];
        }

        $summary = [];
        if (!empty($run['summary_json'])) {
            $decoded = json_decode($run['summary_json'], true);
            if (is_array($decoded)) {
                $summary = $decoded;
            }
        }
        if (!empty($summary['paused_at'])) {
            $pausedSec = max(0, time() - strtotime($summary['paused_at']));
            $summary['pause_accum'] = (int) ($summary['pause_accum'] ?? 0) + $pausedSec;
            unset($summary['paused_at']);
        }

        Db::getInstance()->update('yuju_audit_runs', [
            'status' => 'running',
            'summary_json' => pSQL(json_encode($summary, JSON_UNESCAPED_UNICODE), true),
            'updated_at' => pSQL(date('Y-m-d H:i:s')),
        ], 'id = ' . (int) $runId);

        return ['success' => true, 'progress' => $this->getProgress((int) $runId)];
    }

    /**
     * Exporta detalles del run a CSV (Excel-compatible).
     *
     * @param int $runId
     * @param string|null $resultFilter
     * @param string $search
     *
     * @return array{success:bool,csv?:string,filename?:string,message?:string}
     */
    public function exportRunCsv($runId, $resultFilter = null, $search = '')
    {
        $run = $this->getRun((int) $runId);
        if (!$run) {
            return ['success' => false, 'message' => 'Run no encontrado.'];
        }

        $details = self::getRunDetails((int) $runId, $resultFilter, 100000, 0, $search);
        $fh = fopen('php://temp', 'r+');
        fprintf($fh, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($fh, [
            'SKU', 'Nombre', 'Resultado', 'ID PS', 'ID Yuju',
            'Stock PS', 'Stock Yuju', 'Precio PS', 'Precio Yuju',
            'Imgs PS', 'Imgs Yuju', 'Diferencias', 'Mensaje',
        ], ';');

        foreach ($details as $d) {
            fputcsv($fh, [
                $d['sku'] ?? '',
                $d['product_name'] ?? '',
                $d['result'] ?? '',
                $d['prestashop_product_id'] ?? '',
                $d['yuju_product_id'] ?? '',
                $d['ps_stock'] ?? '',
                $d['yuju_stock'] ?? '',
                $d['ps_price'] ?? '',
                $d['yuju_price'] ?? '',
                $d['ps_images_count'] ?? '',
                $d['yuju_images_count'] ?? '',
                $d['diffs_json'] ?? '',
                $d['message'] ?? '',
            ], ';');
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);

        return [
            'success' => true,
            'csv' => $csv,
            'filename' => 'yuju_auditoria_run_' . (int) $runId . '.csv',
        ];
    }

    /**
     * Ejecuta el run completo (cron silencioso).
     *
     * @param int $runId
     * @param int $maxSeconds
     * @return array
     */
    public function runUntilComplete($runId, $maxSeconds = 240)
    {
        $started = time();
        $chunkSize = (int) YujuConfig::get('YUJU_AUDIT_CHUNK_SIZE', 200);
        $last = null;

        while (true) {
            if ((time() - $started) >= $maxSeconds) {
                break;
            }
            $last = $this->processChunk($runId, $chunkSize);
            if (empty($last['success']) || !empty($last['finished']) || !empty($last['paused'])) {
                break;
            }
        }

        return $last ?: ['success' => false, 'message' => 'No se procesó ningún chunk.'];
    }

    /**
     * @param int $runId
     * @return array
     */
    public function getProgress($runId)
    {
        $run = $this->getRun((int) $runId);
        if (!$run) {
            return [
                'run_id' => (int) $runId,
                'status' => 'missing',
                'total' => 0,
                'processed' => 0,
                'percent' => 0,
            ];
        }

        $total = max(0, (int) $run['total']);
        $processed = max(0, (int) $run['processed']);
        $percent = $total > 0 ? round(($processed / $total) * 100, 1) : 0;
        $endRef = !empty($run['finished_at']) ? $run['finished_at'] : date('Y-m-d H:i:s');
        $duration = isset($run['duration_seconds']) && $run['duration_seconds'] !== null
            ? (int) $run['duration_seconds']
            : $this->computeDurationSeconds($run['started_at'], $endRef, $run);

        return [
            'run_id' => (int) $run['id'],
            'status' => $run['status'],
            'trigger' => $run['trigger'],
            'mode' => $run['mode'],
            'audit_stock' => (int) $run['audit_stock'],
            'audit_price' => (int) $run['audit_price'],
            'audit_images' => (int) $run['audit_images'],
            'total' => $total,
            'processed' => $processed,
            'matched' => (int) $run['matched'],
            'diff_found' => (int) $run['diff_found'],
            'fixed' => (int) $run['fixed'],
            'errors' => (int) $run['errors'],
            'not_found' => (int) $run['not_found'],
            'percent' => $percent,
            'started_at' => $run['started_at'],
            'finished_at' => $run['finished_at'],
            'duration_seconds' => $duration,
            'duration_human' => $this->formatDuration($duration),
            'error_message' => $run['error_message'],
        ];
    }

    /**
     * @param int $runId
     * @return array|false
     */
    public function getRun($runId)
    {
        return Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'yuju_audit_runs` WHERE `id` = ' . (int) $runId
        );
    }

    /**
     * Estadísticas agregadas para monitoreo.
     *
     * @param int $limit
     * @return array
     */
    public static function getMonitoringStats($limit = 30)
    {
        $limit = max(1, min(100, (int) $limit));
        $runs = Db::getInstance()->executeS(
            'SELECT `id`, `trigger`, `mode`, `status`, `total`, `processed`, `matched`, `diff_found`, `fixed`, `errors`, `not_found`,
                    `audit_stock`, `audit_price`, `audit_images`, `started_at`, `finished_at`, `duration_seconds`
             FROM `' . _DB_PREFIX_ . 'yuju_audit_runs`
             ORDER BY `id` DESC
             LIMIT ' . (int) $limit
        );
        if (!is_array($runs)) {
            $runs = [];
        }
        foreach ($runs as &$runRow) {
            $dur = isset($runRow['duration_seconds']) ? (int) $runRow['duration_seconds'] : 0;
            if ($dur <= 0 && !empty($runRow['started_at'])) {
                $end = !empty($runRow['finished_at']) ? strtotime($runRow['finished_at']) : time();
                $start = strtotime($runRow['started_at']);
                if ($start) {
                    $dur = max(0, $end - $start);
                }
            }
            $runRow['duration_seconds'] = $dur;
            $m = floor($dur / 60);
            $s = $dur % 60;
            $runRow['duration_human'] = $m . 'm ' . str_pad((string) $s, 2, '0', STR_PAD_LEFT) . 's';
        }
        unset($runRow);

        $diffTypes = Db::getInstance()->getRow(
            'SELECT
                SUM(CASE WHEN diffs_json LIKE \'%\"field\":\"stock\"%\' THEN 1 ELSE 0 END) AS stock_diffs,
                SUM(CASE WHEN diffs_json LIKE \'%\"field\":\"price\"%\' THEN 1 ELSE 0 END) AS price_diffs,
                SUM(CASE WHEN diffs_json LIKE \'%\"field\":\"images\"%\' THEN 1 ELSE 0 END) AS images_diffs
             FROM `' . _DB_PREFIX_ . 'yuju_audit_run_details`
             WHERE `result` IN (\'diff_fixed\', \'diff_error\')'
        );

        $totals = Db::getInstance()->getRow(
            'SELECT
                COUNT(*) AS runs_count,
                COALESCE((
                    SELECT latest_run.matched
                    FROM `' . _DB_PREFIX_ . 'yuju_audit_runs` latest_run
                    WHERE latest_run.status = \'completed\'
                    ORDER BY latest_run.id DESC
                    LIMIT 1
                ), 0) AS sum_matched,
                COALESCE(SUM(diff_found), 0) AS sum_diff,
                COALESCE(SUM(fixed), 0) AS sum_fixed,
                COALESCE(SUM(errors), 0) AS sum_errors
             FROM `' . _DB_PREFIX_ . 'yuju_audit_runs`
             WHERE `status` = \'completed\''
        );

        $sumDiff = (int) ($totals['sum_diff'] ?? 0);
        $sumFixed = (int) ($totals['sum_fixed'] ?? 0);
        $fixRate = $sumDiff > 0 ? round(($sumFixed / $sumDiff) * 100, 1) : 100;

        return [
            'runs' => $runs,
            'totals' => [
                'runs_count' => (int) ($totals['runs_count'] ?? 0),
                'sum_matched' => (int) ($totals['sum_matched'] ?? 0),
                'sum_diff' => $sumDiff,
                'sum_fixed' => $sumFixed,
                'sum_errors' => (int) ($totals['sum_errors'] ?? 0),
                'fix_rate' => $fixRate,
            ],
            'diff_types' => [
                'stock' => (int) ($diffTypes['stock_diffs'] ?? 0),
                'price' => (int) ($diffTypes['price_diffs'] ?? 0),
                'images' => (int) ($diffTypes['images_diffs'] ?? 0),
            ],
        ];
    }

    /**
     * @param int $runId
     * @param string|null $resultFilter
     * @param int $limit
     * @param int $offset
     * @return array
     */
    /**
     * Envía a Yuju los valores actuales de PrestaShop para los detalles seleccionados.
     * Nunca escribe ni modifica el catálogo de PrestaShop.
     *
     * @param int $runId
     * @param array $detailIds
     * @return array
     */
    /**
     * Histórico persistente de tareas de ofertas masivas en un único archivo.
     * El mismo archivo se actualiza cuando cambia el estado de cada tarea.
     */
    protected static function bulkOfferTaskFile()
    {
        $dir = dirname(__FILE__) . '/../logs/';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir . 'yuju_bulk_offer_tasks.json';
    }

    /**
     * Lock separado para serializar toda la operación leer-modificar-escribir.
     * LOCK_EX en file_put_contents por sí solo no protege la lectura previa.
     */
    protected static function withBulkOfferTaskStoreLock(callable $callback)
    {
        $file = self::bulkOfferTaskFile();
        $lock = @fopen($file . '.lock', 'c');
        if (!$lock || !@flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            error_log('[Yuju] No se pudo bloquear el histórico de tareas masivas: ' . $file);
            return false;
        }

        try {
            return $callback();
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    protected static function readBulkOfferTaskStore()
    {
        $file = self::bulkOfferTaskFile();
        if (!is_file($file)) {
            return ['tasks' => [], 'history' => []];
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            error_log('[Yuju] No se pudo leer el histórico de tareas masivas: ' . $file);
            return ['tasks' => [], 'history' => [], '_store_error' => 'read_failed'];
        }
        $store = json_decode((string) $raw, true);
        if (!is_array($store) || json_last_error() !== JSON_ERROR_NONE) {
            // Nunca tratar un archivo dañado como historial vacío: podría sobrescribirse
            // y perder registros previos. Se conserva intacto para recuperación manual.
            error_log('[Yuju] JSON inválido en el histórico de tareas masivas; no se sobrescribirá: ' . $file);
            return ['tasks' => [], 'history' => [], '_store_error' => 'invalid_json'];
        }
        $store['tasks'] = isset($store['tasks']) && is_array($store['tasks']) ? $store['tasks'] : [];
        $store['history'] = isset($store['history']) && is_array($store['history']) ? $store['history'] : [];
        return $store;
    }

    protected static function writeBulkOfferTaskStore(array $store)
    {
        $file = self::bulkOfferTaskFile();
        $dir = dirname($file);
        if (!is_dir($dir) || !is_writable($dir)) {
            error_log('[Yuju] Directorio de histórico de tareas masivas inexistente o no escribible: ' . $dir);
            return false;
        }

        $json = json_encode($store, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            error_log('[Yuju] No se pudo codificar el histórico de tareas masivas: ' . json_last_error_msg());
            return false;
        }

        $tmp = $file . '.tmp.' . getmypid() . '.' . str_replace('.', '', uniqid('', true));
        $bytes = @file_put_contents($tmp, $json . PHP_EOL);
        if ($bytes === false || $bytes !== strlen($json . PHP_EOL)) {
            @unlink($tmp);
            error_log('[Yuju] Escritura incompleta del histórico de tareas masivas: ' . $file);
            return false;
        }
        @chmod($tmp, 0644);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            error_log('[Yuju] No se pudo reemplazar atómicamente el histórico de tareas masivas: ' . $file);
            return false;
        }

        // Verificar que el archivo final se pueda leer y decodificar.
        $saved = @file_get_contents($file);
        $decoded = json_decode((string) $saved, true);
        if ($saved === false || !is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
            error_log('[Yuju] Verificación posterior al guardado falló: ' . $file);
            return false;
        }
        return true;
    }

    public static function recordBulkOfferTask(array $task)
    {
        $id = trim((string) ($task['id_task'] ?? ''));
        if ($id === '') {
            error_log('[Yuju] Se intentó registrar una tarea masiva sin id_task.');
            return false;
        }

        return self::withBulkOfferTaskStoreLock(static function () use ($task, $id) {
            $store = self::readBulkOfferTaskStore();
            if (!empty($store['_store_error'])) {
                // Dejar una copia recuperable sin tocar ni sobrescribir el archivo original.
                $journal = self::bulkOfferTaskFile() . '.recovery.jsonl';
                $line = json_encode([
                    'recorded_at' => date('Y-m-d H:i:s'),
                    'reason' => $store['_store_error'],
                    'task' => $task,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($line !== false) {
                    @file_put_contents($journal, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
                }
                return false;
            }

            $now = date('Y-m-d H:i:s');
            $existing = $store['tasks'][$id] ?? [];
            $task['id_task'] = $id;
            $task['submitted_at'] = $existing['submitted_at'] ?? ($task['submitted_at'] ?? $now);
            $task['updated_at'] = $now;
            $task['status'] = $task['status'] ?? 'CREATED';
            $task['history'] = isset($existing['history']) && is_array($existing['history']) ? $existing['history'] : [];
            $task['history'][] = [
                'at' => $now,
                'status' => $task['status'],
                'message' => $task['message'] ?? 'Tarea creada en Yuju.',
            ];
            $store['tasks'][$id] = $task;
            $store['history'][] = [
                'at' => $now,
                'id_task' => $id,
                'status' => $task['status'],
                'message' => $task['message'] ?? 'Tarea creada en Yuju.',
            ];

            if (self::writeBulkOfferTaskStore($store)) {
                return true;
            }

            // El ID y la respuesta de creación quedan en un diario de recuperación
            // aunque falle el archivo principal. No volver a enviar la tarea a Yuju.
            $journal = self::bulkOfferTaskFile() . '.recovery.jsonl';
            $line = json_encode([
                'recorded_at' => $now,
                'reason' => 'store_write_failed',
                'task' => $task,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($line !== false && @file_put_contents($journal, $line . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
                error_log('[Yuju] Falló también el diario de recuperación para la tarea #' . $id);
            }
            return false;
        });
    }

    /**
     * Genera un mensaje coherente con el estado y los contadores reportados por Yuju.
     */
    protected static function getBulkOfferTaskStatusMessage($status, $successCount, $errorsCount)
    {
        $status = strtoupper((string) $status);
        $successCount = (int) $successCount;
        $errorsCount = (int) $errorsCount;

        if ($status === 'COMPLETED') {
            return $errorsCount > 0
                ? sprintf('Tarea completada en Yuju con errores. Correctos: %d; errores: %d.', $successCount, $errorsCount)
                : sprintf('Tarea completada correctamente en Yuju: %d ofertas procesadas, sin errores.', $successCount);
        }
        if (in_array($status, ['FAILED', 'ERROR', 'CANCELLED'], true)) {
            return sprintf('La tarea terminó con estado %s en Yuju. Correctos: %d; errores: %d.', $status, $successCount, $errorsCount);
        }
        if (in_array($status, ['PROCESSING', 'IN_PROGRESS', 'RUNNING'], true)) {
            return 'La tarea se está procesando en Yuju.';
        }
        if (in_array($status, ['CREATED', 'PENDING', 'QUEUED'], true)) {
            return 'La tarea está pendiente de procesamiento en Yuju.';
        }

        return sprintf('Estado reportado por Yuju: %s. Correctos: %d; errores: %d.', $status !== '' ? $status : 'DESCONOCIDO', $successCount, $errorsCount);
    }

    /**
     * Recupera los detalles por SKU aunque Yuju los anide bajo data/results/items.
     * Se conserva también la respuesta completa para diagnóstico si Yuju solo devuelve contadores.
     */
    protected static function extractBulkOfferTaskDetails($payload)
    {
        if (!is_array($payload)) {
            return [];
        }

        $detailKeys = ['details', 'error_details', 'errors_details', 'errorDetails', 'errorsDetails', 'errors', 'items', 'results', 'rows'];
        foreach ($detailKeys as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                $candidate = $payload[$key];
                if (isset($candidate['sku']) || isset($candidate['SKU'])) {
                    $candidate = [$candidate];
                }
                if (array_values($candidate) === $candidate && !empty($candidate)) {
                    return $candidate;
                }
                if (!empty($candidate)) {
                    $nested = self::extractBulkOfferTaskDetails($candidate);
                    if (!empty($nested)) {
                        return $nested;
                    }
                }
            }
        }

        foreach ($payload as $value) {
            if (is_array($value)) {
                $nested = self::extractBulkOfferTaskDetails($value);
                if (!empty($nested)) {
                    return $nested;
                }
            }
        }
        return [];
    }

    /**
     * Actualiza el estado de las tareas activas y guarda el histórico en el mismo archivo.
     */
    public static function refreshBulkOfferTaskHistory()
    {
        $tasks = self::withBulkOfferTaskStoreLock(static function () {
            return self::refreshBulkOfferTaskHistoryLocked();
        });

        // Si no fue posible adquirir el lock, devolver el último estado legible
        // para que el endpoint AJAX no intente serializar false como una lista.
        return is_array($tasks) ? $tasks : array_values(self::readBulkOfferTaskStore()['tasks']);
    }

    protected static function refreshBulkOfferTaskHistoryLocked()
    {
        $store = self::readBulkOfferTaskStore();
        if (empty($store['tasks'])) {
            return array_values($store['tasks']);
        }
        $api = new YujuApiClient();
        $active = ['CREATED', 'PENDING', 'PROCESSING', 'IN_PROGRESS', 'RUNNING', 'QUEUED'];
        $changed = false;
        foreach ($store['tasks'] as $id => &$task) {
            $currentStatus = strtoupper((string) ($task['status'] ?? ''));
            // Reconsultar una vez las tareas antiguas terminadas con errores y sin
            // respuesta API guardada: así se intenta recuperar el detalle que antes no se almacenaba.
            $needsErrorDetails = (int) ($task['errors_count'] ?? 0) > 0
                && empty($task['details'])
                && empty($task['api_response']);
            if (!in_array($currentStatus, $active, true) && !$needsErrorDetails) {
                // Corrige mensajes de tareas terminales sin generar llamadas API innecesarias.
                $currentMessage = self::getBulkOfferTaskStatusMessage(
                    $currentStatus,
                    $task['success_count'] ?? 0,
                    $task['errors_count'] ?? 0
                );
                if (($task['message'] ?? '') !== $currentMessage) {
                    $task['message'] = $currentMessage;
                    $changed = true;
                }
                continue;
            }
            $response = $api->getBulkOfferTaskStatus($id);
            if (empty($response['success']) || !is_array($response['data'] ?? null)) {
                $task['last_check_error'] = (string) ($response['message'] ?? 'No se pudo consultar el estado.');
                $task['last_checked_at'] = date('Y-m-d H:i:s');
                $changed = true;
                continue;
            }
            $data = $response['data'];
            $status = strtoupper((string) ($data['status'] ?? ($data['data']['status'] ?? $task['status'])));
            $normalized = [
                'status' => $status,
                'total_rows' => (int) ($data['total_rows'] ?? $data['data']['total_rows'] ?? ($task['total_rows'] ?? 0)),
                'found_skus' => (int) ($data['found_skus'] ?? $data['data']['found_skus'] ?? ($task['found_skus'] ?? 0)),
                'success_count' => (int) ($data['success'] ?? $data['data']['success'] ?? ($task['success_count'] ?? 0)),
                'errors_count' => (int) ($data['errors'] ?? $data['data']['errors'] ?? ($task['errors_count'] ?? 0)),
                'details' => self::extractBulkOfferTaskDetails($data) ?: ($task['details'] ?? []),
                'api_response' => $data,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $oldStatus = strtoupper((string) ($task['status'] ?? ''));
            $oldSummary = json_encode([
                $task['total_rows'] ?? 0, $task['found_skus'] ?? 0,
                $task['success_count'] ?? 0, $task['errors_count'] ?? 0,
            ]);
            $newSummary = json_encode([
                $normalized['total_rows'], $normalized['found_skus'],
                $normalized['success_count'], $normalized['errors_count'],
            ]);
            $task = array_merge($task, $normalized);
            $task['message'] = self::getBulkOfferTaskStatusMessage($status, $normalized['success_count'], $normalized['errors_count']);
            $changed = true;
            unset($task['last_check_error']);
            $task['last_checked_at'] = $normalized['updated_at'];
            if ($oldStatus !== $status || $oldSummary !== $newSummary) {
                $message = 'Estado consultado en Yuju';
                $event = [
                    'at' => $normalized['updated_at'],
                    'id_task' => (string) $id,
                    'status' => $status,
                    'message' => $message,
                    'success_count' => $normalized['success_count'],
                    'errors_count' => $normalized['errors_count'],
                ];
                $store['history'][] = $event;
                if (!isset($task['history']) || !is_array($task['history'])) {
                    $task['history'] = [];
                }
                $task['history'][] = $event;
                $changed = true;
            }
        }
        unset($task);
        if ($changed && !self::writeBulkOfferTaskStore($store)) {
            error_log('[Yuju] No se pudieron persistir las actualizaciones del estado de tareas masivas.');
        }
        return array_values($store['tasks']);
    }

    /**
     * Recupera en el historial local una tarea ya existente en Yuju, sin reenviarla.
     * Útil cuando Yuju creó la tarea pero falló el registro local.
     */
    public static function recoverBulkOfferTaskById($idTask)
    {
        $idTask = trim((string) $idTask);
        if ($idTask === '') {
            return ['success' => false, 'message' => 'Indique el ID de tarea de Yuju.'];
        }

        $api = new YujuApiClient();
        $response = $api->getBulkOfferTaskStatus($idTask);
        if (empty($response['success']) || !is_array($response['data'] ?? null)) {
            return [
                'success' => false,
                'message' => (string) ($response['message'] ?? 'No se pudo consultar la tarea en Yuju.'),
            ];
        }

        $data = $response['data'];
        $status = strtoupper((string) ($data['status'] ?? $data['data']['status'] ?? 'UNKNOWN'));
        $total = (int) ($data['total_rows'] ?? $data['data']['total_rows'] ?? 0);
        $found = (int) ($data['found_skus'] ?? $data['data']['found_skus'] ?? 0);
        $successCount = (int) ($data['success'] ?? $data['data']['success'] ?? 0);
        $errorsCount = (int) ($data['errors'] ?? $data['data']['errors'] ?? 0);
        $task = [
            'id_task' => $idTask,
            'status' => $status,
            'sku_count' => $total,
            'total_rows' => $total,
            'found_skus' => $found,
            'success_count' => $successCount,
            'errors_count' => $errorsCount,
            'details' => self::extractBulkOfferTaskDetails($data),
            'api_response' => $data,
            'message' => self::getBulkOfferTaskStatusMessage($status, $successCount, $errorsCount),
            'recovered' => true,
            'recovered_at' => date('Y-m-d H:i:s'),
        ];

        if (!self::recordBulkOfferTask($task)) {
            return [
                'success' => false,
                'message' => 'Yuju devolvió la tarea #' . $idTask . ', pero no se pudo guardar el histórico local. Revise permisos y el archivo de recuperación.',
            ];
        }

        return ['success' => true, 'task' => $task, 'message' => 'Tarea #' . $idTask . ' recuperada desde Yuju.'];
    }

    public static function getBulkOfferTaskHistory($refresh = false)
    {
        if ($refresh) {
            return self::refreshBulkOfferTaskHistory();
        }
        return array_values(self::readBulkOfferTaskStore()['tasks']);
    }

    /**
     * Envía ofertas en lote. Si Yuju rechaza un lote por validación de SKU,
     * lo divide recursivamente para aislar los SKU problemáticos sin perder los válidos.
     *
     * Los errores de conexión/autorización/servidor no se reintentan por SKU para
     * evitar multiplicar llamadas cuando el problema no depende de un producto.
     */
    protected function submitBulkOffersResiliently(array $offers, $retryBusy = true)
    {
        $out = ['tasks' => [], 'failed' => []];
        if (empty($offers)) {
            return $out;
        }
        if ($this->bulkSubmitCalls >= self::BULK_SUBMIT_MAX_CALLS) {
            return $this->failAllOffers($offers, 'Se alcanzó el límite de envíos de esta operación; vuelva a enviar estos SKU.');
        }
        $this->bulkSubmitCalls++;

        $response = $this->api->createBulkOfferTask($offers);
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $taskId = trim((string) ($response['id_task'] ?? $data['id_task'] ?? $data['task_id'] ?? $data['idTask'] ?? ''));
        $accepted = !empty($response['success']) && $taskId !== '';

        if ($accepted) {
            $status = strtoupper((string) ($data['status'] ?? 'CREATED'));
            $skus = array_values(array_map(static function ($offer) {
                return (string) ($offer['sku'] ?? '');
            }, $offers));
            $historySaved = self::recordBulkOfferTask(array_merge([
                'id_task' => $taskId,
                'run_id' => (int) ($this->activeBulkRunId ?? 0),
                'status' => $status,
                'sku_count' => count($offers),
                'total_rows' => count($offers),
                'success_count' => 0,
                'errors_count' => 0,
                'message' => (string) ($data['message'] ?? $response['message'] ?? 'Yuju creó la tarea; el procesamiento de cada SKU sigue pendiente de confirmación.'),
                'skus' => $skus,
                'submitted_offers' => array_values($offers),
                'submission_response' => [
                    'success' => !empty($response['success']),
                    'http_code' => (int) ($response['http_code'] ?? 0),
                    'message' => (string) ($response['message'] ?? ''),
                    'data' => $data,
                    'raw_response' => (string) ($response['raw_response'] ?? ''),
                ],
            ], $this->bulkTaskExtra));
            $out['tasks'][] = [
                'id_task' => $taskId,
                'offers' => $offers,
                'history_saved' => $historySaved,
            ];
            return $out;
        }

        $httpCode = (int) ($response['http_code'] ?? 0);
        $apiStatus = strtoupper((string) ($data['status'] ?? ''));
        $message = trim((string) ($response['message'] ?? 'Yuju rechazó la actualización masiva.'));
        $currentTaskId = trim((string) ($response['current_id_task'] ?? ($data['details']['current_id_task'] ?? $data['current_id_task'] ?? '')));

        // Si otra tarea está en curso, esperar y reintentar el mismo bloque una sola vez.
        if ((!empty($response['rejected']) || $apiStatus === 'REJECTED') && $currentTaskId !== '') {
            if ($retryBusy) {
                $this->waitMassOfferTask($currentTaskId, 90);
                $this->bulkSubmitCalls--;
                return $this->submitBulkOffersResiliently($offers, false);
            }
            return $this->failAllOffers($offers, $message);
        }

        // Incluye 2xx sin ID de tarea: dividir para aislar el SKU que causa el rechazo.
        $splittable = in_array($httpCode, [400, 422], true)
            || $apiStatus === 'REJECTED'
            || !empty($response['rejected'])
            || ($httpCode >= 200 && $httpCode < 300);
        if ($splittable && count($offers) > 1) {
            $middle = (int) floor(count($offers) / 2);
            $left = $this->submitBulkOffersResiliently(array_slice($offers, 0, $middle), $retryBusy);
            $right = $this->submitBulkOffersResiliently(array_slice($offers, $middle), $retryBusy);
            return [
                'tasks' => array_merge($left['tasks'], $right['tasks']),
                'failed' => array_merge($left['failed'], $right['failed']),
            ];
        }

        return $this->failAllOffers($offers, $message !== '' ? $message : 'Yuju rechazó este SKU.');
    }

    /**
     * Devuelve una estructura uniforme para SKU que no pudieron enviarse.
     */
    protected function failAllOffers(array $offers, $message)
    {
        $out = ['tasks' => [], 'failed' => []];
        foreach ($offers as $offer) {
            $out['failed'][] = [
                'sku' => (string) ($offer['sku'] ?? ''),
                'success' => false,
                'message' => (string) $message,
            ];
        }
        return $out;
    }

    /**
     * Calcula el precio de envío según el mapeo activo del campo destino "price".
     * Mantiene la semántica de YujuProductManager para las fuentes de precio conocidas.
     *
     * @return float|null null si la fuente mapeada no puede resolverse de forma segura
     */
    protected function getMappedYujuPrice($idProduct, $idProductAttribute = 0, $idLang = null)
    {
        // Se consulta una sola vez por instancia: la auditoría llama a este método por cada SKU.
        if ($this->priceMappingCache === null) {
            $this->priceMappingCache = Db::getInstance()->getRow(
                'SELECT prestashop_field, transformation_rule
                 FROM `' . _DB_PREFIX_ . 'yuju_product_mapping`
                 WHERE yuju_field = \'price\' AND is_active = 1
                 ORDER BY prestashop_field DESC, id_mapping DESC'
            ) ?: [];
        }
        $mapping = $this->priceMappingCache;

        // YujuProductManager procesa los mapeos activos ordenados por prestashop_field
        // ascendente; si hay duplicados para el destino "price", el último sobrescribe
        // a los anteriores. Elegimos aquí el mismo mapeo efectivo para evitar que la
        // auditoría envíe un precio distinto al que produciría la sincronización normal.
        // Si no existe mapeo activo, conservar compatibilidad con el campo base "price".
        $source = !empty($mapping['prestashop_field'])
            ? trim((string) $mapping['prestashop_field'])
            : 'price';

        // Los precios calculados (final/con IVA/sin IVA) no necesitan cargar el objeto Product.
        $product = null;
        if (!in_array($source, ['price_final', 'price_with_tax', 'price_without_tax'], true)) {
            $product = new Product((int) $idProduct, false, $idLang ? (int) $idLang : null);
            if (!Validate::isLoadedObject($product)) {
                return null;
            }
        }

        switch ($source) {
            case 'price':
                $value = (float) $product->price;
                break;
            case 'price_final':
                $value = (float) Product::getPriceStatic((int) $idProduct, true, $idProductAttribute ?: null, 2, null, false, true);
                break;
            case 'price_with_tax':
                $value = (float) Product::getPriceStatic((int) $idProduct, true, $idProductAttribute ?: null, 2, null, false, false);
                break;
            case 'price_without_tax':
                $value = (float) Product::getPriceStatic((int) $idProduct, false, $idProductAttribute ?: null, 2, null, false, false);
                break;
            case 'wholesale_price':
                $value = (float) $product->wholesale_price;
                break;
            default:
                // Solo aceptar campos numéricos reales del objeto Product; no asumir
                // que un campo arbitrario representa un precio.
                if (isset($product->{$source}) && is_numeric($product->{$source})) {
                    $value = (float) $product->{$source};
                } else {
                    return null;
                }
                break;
        }

        // Aplicar reglas compatibles con valores numéricos. No ejecutar código custom.
        $rule = (string) ($mapping['transformation_rule'] ?? 'none');
        if ($rule === 'currency_convert') {
            // La conversión monetaria no está implementada en el módulo; conservar valor origen.
        } elseif ($rule !== '' && !in_array($rule, ['none', 'uppercase', 'lowercase', 'capitalize', 'strip_html', 'date_format', 'custom'], true)) {
            return null;
        }

        return round($value, 2);
    }

    /**
     * Envía stock/precio de todos los productos seleccionados en una sola tarea masiva.
     * Las imágenes, cuando están habilitadas, se actualizan aparte porque no forman parte
     * del endpoint de ofertas masivas. PrestaShop sigue siendo la fuente de verdad.
     */
    public function updateSelectedFromPrestaShop($runId, array $detailIds)
    {
        $runId = (int) $runId;
        $detailIds = array_values(array_unique(array_filter(array_map('intval', $detailIds))));
        if ($runId <= 0 || empty($detailIds)) {
            return ['success' => false, 'message' => 'Seleccione al menos un producto de la auditoría.'];
        }
        $run = $this->getRun($runId);
        if (!$run) {
            return ['success' => false, 'message' => 'La auditoría seleccionada no existe.'];
        }

        $results = ['updated' => 0, 'failed' => 0, 'skipped' => 0, 'submitted' => 0, 'task_id' => null, 'items' => []];
        $bulkOffers = [];
        $bulkDetailIds = [];
        $idLang = (int) Configuration::get('PS_LANG_DEFAULT');
        $idShop = (int) Context::getContext()->shop->id;

        foreach ($detailIds as $detailId) {
            $row = Db::getInstance()->getRow(
                'SELECT * FROM ' . _DB_PREFIX_ . 'yuju_audit_run_details
                 WHERE id = ' . (int) $detailId . ' AND id_audit_run = ' . (int) $runId
            );
            if (!$row) {
                $results['skipped']++;
                $results['items'][] = ['sku' => '', 'success' => false, 'message' => 'El registro seleccionado no pertenece a esta auditoría.'];
                continue;
            }
            $sku = trim((string) ($row['sku'] ?? ''));
            $yujuId = trim((string) ($row['yuju_product_id'] ?? ''));
            if ($sku === '') {
                $results['skipped']++;
                $results['items'][] = ['sku' => '', 'success' => false, 'message' => 'El registro no tiene SKU.'];
                continue;
            }

            $idProduct = 0;
            $idProductAttribute = 0;
            $attribute = Db::getInstance()->getRow(
                "SELECT id_product, id_product_attribute FROM " . _DB_PREFIX_ . "product_attribute
                 WHERE reference = '" . pSQL($sku) . "' ORDER BY id_product_attribute ASC"
            );
            if (!empty($attribute)) {
                $idProduct = (int) $attribute['id_product'];
                $idProductAttribute = (int) $attribute['id_product_attribute'];
            } else {
                $idProduct = (int) Db::getInstance()->getValue(
                    "SELECT id_product FROM " . _DB_PREFIX_ . "product
                     WHERE reference = '" . pSQL($sku) . "' ORDER BY id_product ASC"
                );
            }
            if ($idProduct <= 0) {
                $results['skipped']++;
                $results['items'][] = ['sku' => $sku, 'success' => false, 'message' => 'No existe una referencia equivalente en PrestaShop.'];
                continue;
            }

            $offer = ['sku' => $sku];
            if (!empty($run['audit_stock'])) {
                $offer['stock'] = max(0, (int) StockAvailable::getQuantityAvailableByProduct($idProduct, $idProductAttribute, $idShop));
            }
            if (!empty($run['audit_price'])) {
                // Resolver de nuevo la fuente del precio usando el mapeo activo hacia Yuju "price".
                // No asumir que el precio a enviar siempre es el precio final.
                $mappedPrice = $this->getMappedYujuPrice($idProduct, $idProductAttribute, $idLang);
                $psPrice = $mappedPrice !== null ? (float) $mappedPrice : 0.0;
                $yujuPrice = isset($row['yuju_price']) ? (float) $row['yuju_price'] : 0.0;
                if ($psPrice <= 0.0) {
                    $results['skipped']++;
                    $results['items'][] = [
                        'sku' => $sku,
                        'success' => false,
                        'message' => 'El precio en PrestaShop es menor o igual a 0. Se omitió únicamente el precio.',
                    ];
                } elseif ($this->isAbruptPriceChangeBlocked($psPrice, $yujuPrice)) {
                    $results['skipped']++;
                    $results['items'][] = [
                        'sku' => $sku,
                        'success' => false,
                        'message' => self::PRICE_SECURITY_MSG . ' Se omitió únicamente el precio por seguridad.',
                    ];
                } else {
                    $offer['price'] = $psPrice;
                }
            }
            if (count($offer) > 1) {
                // La misma referencia repetida en el lote invalida el archivo JSONL completo.
                $bulkOffers[$sku] = $offer;
                $bulkDetailIds[$sku] = (int) $detailId;
            } else {
                $results['skipped']++;
                if (empty($run['audit_images'])) {
                    $results['items'][] = ['sku' => $sku, 'success' => false, 'message' => 'No hay campos de stock/precio habilitados para enviar.'];
                }
            }

            if (!empty($run['audit_images'])) {
                if ($yujuId === '') {
                    $results['skipped']++;
                    $results['items'][] = ['sku' => $sku, 'success' => false, 'message' => 'No hay ID de Yuju para actualizar las imágenes.'];
                } else {
                    $product = new Product($idProduct, false, $idLang);
                    $imagePayload = ['images' => $this->getPrestaShopImageUrls($idProduct, $idLang, $product)];
                    $imageResponse = $this->api->updateProduct($yujuId, $imagePayload);
                    $imageOk = !empty($imageResponse['success']);
                    if (!$imageOk) {
                        $results['failed']++;
                    }
                    $results['items'][] = [
                        'sku' => $sku,
                        'success' => $imageOk,
                        'message' => $imageOk ? 'Imágenes actualizadas en Yuju.' : (string) ($imageResponse['message'] ?? 'Falló la actualización de imágenes.'),
                    ];
                }
            }
        }

        if (!empty($bulkOffers)) {
            $this->activeBulkRunId = $runId;
            $this->bulkSubmitCalls = 0;
            $bulkResult = $this->submitBulkOffersResiliently(array_values($bulkOffers));
            unset($this->activeBulkRunId);

            foreach ($bulkResult['tasks'] as $task) {
                $taskId = (string) $task['id_task'];
                $results['task_id'] = $results['task_id'] ?: $taskId;
                $count = count($task['offers']);
                $results['submitted'] += $count;
                // La creación de la tarea no confirma actualizaciones; solo la consulta de estado
                // permite conocer cuántos SKU terminaron correctamente.

                foreach ($task['offers'] as $offer) {
                    $sku = (string) ($offer['sku'] ?? '');
                    $pendingMessage = 'Solicitud aceptada en tarea Yuju #' . $taskId . '; actualización pendiente de confirmación.';
                    if (isset($bulkDetailIds[$sku])) {
                        Db::getInstance()->update('yuju_audit_run_details', [
                            'message' => pSQL($pendingMessage),
                        ], 'id = ' . (int) $bulkDetailIds[$sku] . ' AND id_audit_run = ' . (int) $runId);
                    }
                    $results['items'][] = [
                        'sku' => $sku,
                        'success' => true,
                        'pending' => true,
                        'task_id' => $taskId,
                        'message' => $pendingMessage,
                    ];
                }

                if (empty($task['history_saved'])) {
                    $results['failed']++;
                    $results['items'][] = [
                        'sku' => '',
                        'success' => false,
                        'message' => 'Yuju aceptó la tarea #' . $taskId . ', pero no se pudo guardar su histórico en logs/yuju_bulk_offer_tasks.json. Verifique permisos de escritura del directorio logs.',
                    ];
                }
            }

            foreach ($bulkResult['failed'] as $failedItem) {
                $results['failed']++;
                $results['items'][] = $failedItem;
            }
        }

        $results['success'] = $results['failed'] === 0 && ($results['submitted'] > 0 || $results['updated'] > 0);
        $results['message'] = 'Enviados a tarea masiva: ' . $results['submitted'] . '; errores: ' . $results['failed'] . '; omitidos/advertencias: ' . $results['skipped'] . '.';
        if ($results['task_id']) {
            $results['message'] .= ' ID de tarea Yuju: ' . $results['task_id'] . ' (el resultado final se actualizará en Registros).';
        }
        return $results;
    }

    public static function getRunDetails($runId, $resultFilter = null, $limit = 100, $offset = 0, $search = '')
    {
        $where = 'id_audit_run = ' . (int) $runId;
        $allowed = ['matched', 'diff_fixed', 'diff_found', 'diff_error', 'not_found'];
        if ($resultFilter === 'diff') {
            $where .= ' AND result IN (\'diff_fixed\',\'diff_found\',\'diff_error\')';
        } elseif ($resultFilter && in_array($resultFilter, $allowed, true)) {
            $where .= ' AND result = \'' . pSQL($resultFilter) . '\'';
        }

        $search = trim((string) $search);
        if ($search !== '') {
            $like = pSQL('%' . $search . '%');
            $where .= ' AND (sku LIKE \'' . $like . '\' OR product_name LIKE \'' . $like . '\' OR message LIKE \'' . $like . '\')';
        }

        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'yuju_audit_run_details`
             WHERE ' . $where . '
             ORDER BY id ASC
             LIMIT ' . (int) $offset . ', ' . (int) $limit
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Carga ofertas desde cache o API offer-report.
     * Prefiere cache local (compartido con sync_products). Si la descarga
     * CloudFront falla (403), reutiliza cache aunque esté vencido.
     *
     * @return array
     */
    protected function loadOffers()
    {
        $cacheFile = $this->cacheDir . self::CACHE_OFFERS_FILE;
        $fromCache = false;
        $cacheAge = null;
        $offers = null;
        $fetchMessage = null;

        if (file_exists($cacheFile)) {
            $cacheAge = time() - filemtime($cacheFile);
            if ($cacheAge <= self::CACHE_MAX_AGE) {
                $decoded = $this->readOffersFromFile($cacheFile);
                if ($decoded !== null) {
                    $offers = $decoded;
                    $fromCache = true;
                }
            }
        }

        if ($offers === null) {
            $fetched = $this->fetchOfferReport();
            if (!empty($fetched['success']) && is_array($fetched['offers'])) {
                $offers = $fetched['offers'];
                @file_put_contents($cacheFile, json_encode($offers, JSON_UNESCAPED_UNICODE));
                $fromCache = false;
                $cacheAge = 0;
            } else {
                $fetchMessage = $fetched['message'] ?? 'No se pudo descargar el reporte de ofertas.';
                // Fallback: cualquier cache usable (aunque > 12h)
                $decoded = $this->readOffersFromFile($cacheFile);
                if ($decoded !== null) {
                    $offers = $decoded;
                    $fromCache = true;
                    $cacheAge = file_exists($cacheFile) ? (time() - filemtime($cacheFile)) : null;
                    $this->logger->warning('Auditoría usando cache de respaldo: ' . $fetchMessage);
                } else {
                    return [
                        'success' => false,
                        'message' => $fetchMessage . ' Ejecute primero la sincronización de productos o espere a que el offer-report esté disponible.',
                    ];
                }
            }
        }

        $offers = $this->normalizeOffersList($offers);
        if ($offers === null) {
            return ['success' => false, 'message' => 'Formato de ofertas inválido.'];
        }

        return [
            'success' => true,
            'offers' => $offers,
            'from_cache' => $fromCache,
            'cache_age' => $cacheAge,
            'fetch_warning' => $fromCache && $fetchMessage ? $fetchMessage : null,
        ];
    }

    /**
     * @param string $file
     *
     * @return array|null
     */
    protected function readOffersFromFile($file)
    {
        if (!file_exists($file) || !is_readable($file)) {
            return null;
        }
        $raw = file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded)) {
            return null;
        }

        return $decoded;
    }

    /**
     * @param array $offers
     *
     * @return array|null
     */
    protected function normalizeOffersList($offers)
    {
        if (!is_array($offers)) {
            return null;
        }
        if (isset($offers['products']) && is_array($offers['products'])) {
            $offers = $offers['products'];
        } elseif (isset($offers['data']) && is_array($offers['data'])) {
            $offers = $offers['data'];
        }
        if (!is_array($offers)) {
            return null;
        }

        return array_values($offers);
    }

    /**
     * Descarga offer-report (mismo flujo que sync_products + reintento 403).
     * CloudFront usa URL firmada: no enviar Authorization.
     *
     * @return array
     */
    protected function fetchOfferReport()
    {
        $oauth = new YujuOAuth();
        $token = $oauth->getValidAccessToken();
        if (!$token) {
            return ['success' => false, 'message' => 'No hay token OAuth válido.'];
        }

        $requestUrl = 'https://api.tp.yuju.io/products-offer-report';
        $urlResult = $this->requestOfferReportUrl($requestUrl, $token);
        if (empty($urlResult['success'])) {
            return $urlResult;
        }

        $downloadUrl = $urlResult['url'];
        $download = $this->downloadOfferJson($downloadUrl);

        // Reintento como en sync_products: 403 → nueva URL → descargar otra vez
        if ((int) ($download['http_code'] ?? 0) === 403) {
            $this->logger->warning('CloudFront 403 en offer-report, reintentando con nueva URL...');
            sleep(2);
            $urlResult = $this->requestOfferReportUrl($requestUrl, $token);
            if (!empty($urlResult['success'])) {
                $downloadUrl = $urlResult['url'];
                $download = $this->downloadOfferJson($downloadUrl);
            }
        }

        if ((int) ($download['http_code'] ?? 0) !== 200 || empty($download['content'])) {
            return [
                'success' => false,
                'message' => 'Error al descargar JSON de ofertas (HTTP ' . (int) ($download['http_code'] ?? 0) . ').',
            ];
        }

        $offers = json_decode($download['content'], true);
        if (!is_array($offers)) {
            return ['success' => false, 'message' => 'JSON de ofertas inválido.'];
        }

        return ['success' => true, 'offers' => $offers];
    }

    /**
     * @param string $requestUrl
     * @param string $token
     *
     * @return array
     */
    protected function requestOfferReportUrl($requestUrl, $token)
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $requestUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
        ]);
        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        $apiResponse = json_decode($response, true);

        if ($httpCode === 200 && isset($apiResponse['message']) && strpos($apiResponse['message'], 'El reporte se puede procesar cada') !== false) {
            return [
                'success' => false,
                'message' => 'API bloqueada: ' . $apiResponse['message'],
                'blocked' => true,
            ];
        }

        if ($httpCode !== 200 || empty($apiResponse['url'])) {
            $detail = is_array($apiResponse) ? json_encode($apiResponse, JSON_UNESCAPED_UNICODE) : (string) $response;

            return [
                'success' => false,
                'message' => 'Error al solicitar offer-report (HTTP ' . $httpCode . '): ' . ($curlError ?: substr($detail, 0, 180)),
            ];
        }

        return ['success' => true, 'url' => $apiResponse['url']];
    }

    /**
     * Descarga JSON desde CloudFront (signed URL). Sin Authorization.
     *
     * @param string $downloadUrl
     *
     * @return array{http_code:int,content:string|false,error:string}
     */
    protected function downloadOfferJson($downloadUrl)
    {
        $attempts = [
            // Igual que sync_products
            [
                'Accept: application/json',
                'User-Agent: PrestaShop-Yuju-Module/1.0',
            ],
            // Algunos CDN firman rechazo con Accept "application/json"
            [
                'User-Agent: PrestaShop-Yuju-Module/1.0',
            ],
            // Último recurso: sin headers custom
            [],
        ];

        $lastCode = 0;
        $lastContent = false;
        $lastError = '';

        foreach ($attempts as $headers) {
            $ch = curl_init();
            $opts = [
                CURLOPT_URL => $downloadUrl,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 180,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_ENCODING => '',
            ];
            if (!empty($headers)) {
                $opts[CURLOPT_HTTPHEADER] = $headers;
            }
            curl_setopt_array($ch, $opts);
            $content = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            $lastCode = $code;
            $lastContent = $content;
            $lastError = $error;

            if ($code === 200 && !empty($content)) {
                return ['http_code' => $code, 'content' => $content, 'error' => ''];
            }
            // Si no es 403, no tiene sentido rotar headers
            if ($code !== 403 && $code !== 0) {
                break;
            }
        }

        return ['http_code' => $lastCode, 'content' => $lastContent, 'error' => $lastError];
    }

    /**
     * Audita una oferta individual y corrige en Yuju si hay diferencias.
     *
     * @param array $offer
     * @param int $auditStock
     * @param int $auditPrice
     * @param int $auditImages
     * @param int $idLang
     * @param bool $applyFixes si false, solo reporta (diff_found) sin PUT a Yuju
     *
     * @return array detail row (sin id_audit_run aún)
     */
    protected function auditSingleOffer(array $offer, $auditStock, $auditPrice, $auditImages, $idLang, $applyFixes = true)
    {
        $sku = $offer['sku'] ?? $offer['sku_simple'] ?? null;
        $yujuId = $offer['id'] ?? $offer['id_product'] ?? null;

        $detail = [
            'prestashop_product_id' => null,
            'yuju_product_id' => $yujuId ? (string) $yujuId : null,
            'sku' => $sku ? (string) $sku : null,
            'sku_simple' => isset($offer['sku_simple']) ? (string) $offer['sku_simple'] : null,
            'parent_id' => isset($offer['parent_id'])
                ? (string) $offer['parent_id']
                : (isset($offer['id_product']) ? (string) $offer['id_product'] : null),
            'ps_stock' => null,
            'yuju_stock' => isset($offer['stock']) ? (int) $offer['stock'] : null,
            'ps_price' => null,
            'yuju_price' => isset($offer['price']) ? (float) $offer['price'] : null,
            'ps_images_count' => null,
            'yuju_images_count' => null,
            'diffs_json' => null,
            'result' => 'matched',
            'message' => '',
        ];

        $idProduct = $this->resolvePrestaShopProductId($sku, $yujuId);
        if (!$idProduct) {
            $detail['result'] = 'not_found';
            $detail['message'] = 'Producto no encontrado en PrestaShop';
            return $detail;
        }

        $detail['prestashop_product_id'] = (int) $idProduct;
        if (!$detail['yuju_product_id']) {
            $mapped = Db::getInstance()->getValue(
                'SELECT yuju_product_id FROM `' . _DB_PREFIX_ . 'yuju_product_status`
                 WHERE prestashop_product_id = ' . (int) $idProduct . ' AND yuju_product_id IS NOT NULL AND yuju_product_id != \'\''
            );
            if ($mapped) {
                $detail['yuju_product_id'] = (string) $mapped;
                $yujuId = $mapped;
            }
        }

        $psStock = max(0, (int) StockAvailable::getQuantityAvailableByProduct((int) $idProduct));
        $product = new Product((int) $idProduct, false, $idLang);
        $psPrice = (float) $product->price;

        $detail['ps_stock'] = $psStock;
        $detail['ps_price'] = $psPrice;

        $diffs = [];
        $updatePayload = [];

        if ($auditStock) {
            $yujuStock = (int) ($offer['stock'] ?? 0);
            $detail['yuju_stock'] = $yujuStock;
            if ($psStock !== $yujuStock) {
                $diffs[] = [
                    'field' => 'stock',
                    'yuju' => $yujuStock,
                    'prestashop' => $psStock,
                ];
                $updatePayload['stock'] = $psStock;
            }
        }

        if ($auditPrice) {
            $yujuPrice = (float) ($offer['price'] ?? 0);
            $detail['yuju_price'] = $yujuPrice;
            if (abs($psPrice - $yujuPrice) > 0.01) {
                $diffs[] = [
                    'field' => 'price',
                    'yuju' => $yujuPrice,
                    'prestashop' => $psPrice,
                ];
                if ($this->isAbruptPriceChangeBlocked($psPrice, $yujuPrice)) {
                    $detail['price_update_blocked'] = true;
                } else {
                    $updatePayload['price'] = $psPrice;
                }
            }
        }

        if ($auditImages) {
            $psImages = $this->getPrestaShopImageUrls((int) $idProduct, $idLang, $product);
            $detail['ps_images_count'] = count($psImages);

            $yujuImages = $this->getYujuImageUrls($yujuId, $offer);
            $detail['yuju_images_count'] = count($yujuImages);

            if (!$this->imagesMatch($psImages, $yujuImages)) {
                $diffs[] = [
                    'field' => 'images',
                    'yuju' => count($yujuImages),
                    'prestashop' => count($psImages),
                ];
                if (!empty($psImages)) {
                    $updatePayload['images'] = $psImages;
                }
            }
        }

        if (empty($diffs)) {
            $detail['result'] = 'matched';
            $detail['message'] = 'Sin diferencias';
            return $detail;
        }

        $detail['diffs_json'] = json_encode($diffs, JSON_UNESCAPED_UNICODE);

        // Solo comparación (pruebas / reanálisis): no escribir en Yuju
        if (!$applyFixes) {
            $detail['result'] = 'diff_found';
            $detail['message'] = 'Diferencia detectada (solo comparación, no se corrigió Yuju): '
                . implode(', ', array_column($diffs, 'field'));
            $this->appendPriceSecurityNote($detail);

            return $detail;
        }

        if (!$yujuId) {
            $detail['result'] = 'diff_error';
            $detail['message'] = 'Hay diferencias pero falta ID de Yuju para corregir';
            $this->appendPriceSecurityNote($detail);
            return $detail;
        }

        if (empty($updatePayload)) {
            // Solo precio bloqueado por seguridad (0 o >50%): no llamar API
            if (!empty($detail['price_update_blocked'])) {
                $detail['result'] = 'diff_found';
                $detail['message'] = self::PRICE_SECURITY_MSG;
                return $detail;
            }
            $detail['result'] = 'diff_error';
            $detail['message'] = 'Hay diferencias pero no hay payload de corrección';
            return $detail;
        }

        // Nunca modificar PrestaShop: solo PUT a Yuju con valores PS
        $response = $this->api->updateProduct($yujuId, $updatePayload);
        if (!empty($response['success'])) {
            $detail['result'] = 'diff_fixed';
            $fieldsFixed = array_keys($updatePayload);
            $detail['message'] = 'Corregido en Yuju: ' . implode(', ', $fieldsFixed);
            $this->appendPriceSecurityNote($detail);
        } else {
            $detail['result'] = 'diff_error';
            $detail['message'] = 'Error al corregir en Yuju: ' . ($response['message'] ?? 'HTTP ' . ($response['http_code'] ?? '?'));
            $this->appendPriceSecurityNote($detail);
        }

        return $detail;
    }

    /**
     * @param string|null $sku
     * @param string|null $yujuId
     * @return int|null
     */
    protected function resolvePrestaShopProductId($sku, $yujuId)
    {
        if ($sku) {
            $id = (int) Db::getInstance()->getValue(
                'SELECT id_product FROM `' . _DB_PREFIX_ . 'product` WHERE reference = \'' . pSQL($sku) . '\''
            );
            if ($id > 0) {
                return $id;
            }
            // Combinaciones: reference en product_attribute
            $id = (int) Db::getInstance()->getValue(
                'SELECT id_product FROM `' . _DB_PREFIX_ . 'product_attribute` WHERE reference = \'' . pSQL($sku) . '\''
            );
            if ($id > 0) {
                return $id;
            }
        }

        if ($yujuId) {
            $id = (int) Db::getInstance()->getValue(
                'SELECT prestashop_product_id FROM `' . _DB_PREFIX_ . 'yuju_product_status`
                 WHERE yuju_product_id = \'' . pSQL((string) $yujuId) . '\''
            );
            if ($id > 0) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    protected function getPrestaShopImageUrls($idProduct, $idLang, Product $product)
    {
        $images = Image::getImages($idLang, $idProduct);
        if (empty($images)) {
            return [];
        }

        $urls = [];
        $context = Context::getContext();
        $linkRewrite = is_array($product->link_rewrite)
            ? ($product->link_rewrite[$idLang] ?? reset($product->link_rewrite))
            : $product->link_rewrite;

        foreach ($images as $image) {
            $urls[] = $context->link->getImageLink($linkRewrite, $image['id_image'], 'large_default');
        }

        return $urls;
    }

    /**
     * @param string|null $yujuId
     * @param array $offer
     * @return string[]
     */
    protected function getYujuImageUrls($yujuId, array $offer)
    {
        if (!empty($offer['images']) && is_array($offer['images'])) {
            return $this->normalizeImageList($offer['images']);
        }

        if (!$yujuId) {
            return [];
        }

        try {
            $response = $this->api->getProduct($yujuId);
            if (empty($response['success'])) {
                return [];
            }
            $data = $response['data'] ?? [];
            if (isset($data['images']) && is_array($data['images'])) {
                return $this->normalizeImageList($data['images']);
            }
            if (isset($data['product']['images']) && is_array($data['product']['images'])) {
                return $this->normalizeImageList($data['product']['images']);
            }
        } catch (Exception $e) {
            $this->logger->warning('No se pudieron obtener imágenes Yuju: ' . $e->getMessage());
        }

        return [];
    }

    /**
     * @param array $images
     * @return string[]
     */
    protected function normalizeImageList(array $images)
    {
        $urls = [];
        foreach ($images as $img) {
            if (is_string($img) && $img !== '') {
                $urls[] = $img;
            } elseif (is_array($img)) {
                $url = $img['url'] ?? $img['src'] ?? $img['link'] ?? null;
                if ($url) {
                    $urls[] = (string) $url;
                }
            }
        }
        return $urls;
    }

    /**
     * Compara por cantidad y basename de URLs (ignora query/CDN host).
     *
     * @param string[] $ps
     * @param string[] $yuju
     * @return bool
     */
    protected function imagesMatch(array $ps, array $yuju)
    {
        if (count($ps) !== count($yuju)) {
            return false;
        }
        if (count($ps) === 0) {
            return true;
        }

        $norm = function ($url) {
            $path = parse_url($url, PHP_URL_PATH);
            return strtolower(basename($path ?: $url));
        };

        $a = array_map($norm, $ps);
        $b = array_map($norm, $yuju);
        sort($a);
        sort($b);

        return $a === $b;
    }

    /**
     * Versión rápida: usa mapa precargado (sin N+1 queries) y evita ObjectModel salvo PUT.
     *
     * @param array $offer
     * @param int $auditStock
     * @param int $auditPrice
     * @param int $auditImages
     * @param int $idLang
     * @param bool $applyFixes
     * @param array $ctx
     *
     * @return array
     */
    protected function auditSingleOfferFast(array $offer, $auditStock, $auditPrice, $auditImages, $idLang, $applyFixes, array $ctx)
    {
        $sku = isset($offer['sku']) ? (string) $offer['sku'] : (isset($offer['sku_simple']) ? (string) $offer['sku_simple'] : null);
        $yujuId = $offer['id'] ?? ($offer['id_product'] ?? null);
        $name = isset($offer['name']) ? (string) $offer['name'] : '';

        $detail = [
            'prestashop_product_id' => null,
            'yuju_product_id' => $yujuId ? (string) $yujuId : null,
            'sku' => $sku,
            'sku_simple' => isset($offer['sku_simple']) ? (string) $offer['sku_simple'] : null,
            'parent_id' => isset($offer['parent_id'])
                ? (string) $offer['parent_id']
                : (isset($offer['id_product']) ? (string) $offer['id_product'] : null),
            'product_name' => $name,
            'ps_stock' => null,
            'yuju_stock' => isset($offer['stock']) ? (int) $offer['stock'] : null,
            'ps_price' => null,
            'yuju_price' => isset($offer['price']) ? (float) $offer['price'] : null,
            'ps_images_count' => null,
            'yuju_images_count' => null,
            'diffs_json' => null,
            'result' => 'matched',
            'message' => '',
            'error_detail' => null,
        ];

        $idProduct = null;
        if ($sku !== null && $sku !== '' && isset($ctx['sku_map'][$sku])) {
            $idProduct = (int) $ctx['sku_map'][$sku];
        }
        if (!$idProduct && $yujuId && isset($ctx['yuju_map'][(string) $yujuId])) {
            $idProduct = (int) $ctx['yuju_map'][(string) $yujuId];
        }
        if (!$idProduct) {
            $detail['result'] = 'not_found';
            $detail['message'] = 'Producto no encontrado en PrestaShop';
            return $detail;
        }

        $detail['prestashop_product_id'] = $idProduct;
        if (!$detail['yuju_product_id'] && isset($ctx['ps_yuju_map'][$idProduct])) {
            $detail['yuju_product_id'] = (string) $ctx['ps_yuju_map'][$idProduct];
            $yujuId = $detail['yuju_product_id'];
        }
        if ($name === '' && isset($ctx['names'][$idProduct])) {
            $detail['product_name'] = (string) $ctx['names'][$idProduct];
        }

        $psStock = isset($ctx['stocks'][$idProduct]) ? max(0, (int) $ctx['stocks'][$idProduct]) : 0;
        // Precio según el mapeo activo hacia Yuju "price" (mismo criterio que "Actualizar seleccionados").
        $mappedPrice = $this->getMappedYujuPrice($idProduct, (int) ($ctx['attr_map'][$sku] ?? 0), $idLang);
        $psPrice = $mappedPrice !== null ? (float) $mappedPrice : 0.0;
        $detail['ps_stock'] = $psStock;
        $detail['ps_price'] = $psPrice;

        $diffs = [];
        $updatePayload = [];

        if ($auditStock) {
            $yujuStock = (int) ($offer['stock'] ?? 0);
            $detail['yuju_stock'] = $yujuStock;
            if ($psStock !== $yujuStock) {
                $diffs[] = ['field' => 'stock', 'yuju' => $yujuStock, 'prestashop' => $psStock];
                $updatePayload['stock'] = $psStock;
            }
        }

        if ($auditPrice) {
            $yujuPrice = (float) ($offer['price'] ?? 0);
            $detail['yuju_price'] = $yujuPrice;
            if (abs($psPrice - $yujuPrice) > 0.01) {
                $diffs[] = ['field' => 'price', 'yuju' => $yujuPrice, 'prestashop' => $psPrice];
                if ($this->isAbruptPriceChangeBlocked($psPrice, $yujuPrice)) {
                    $detail['price_update_blocked'] = true;
                } else {
                    $updatePayload['price'] = $psPrice;
                }
            }
        }

        if ($auditImages) {
            $psImgCount = isset($ctx['image_counts'][$idProduct]) ? (int) $ctx['image_counts'][$idProduct] : 0;
            $yujuImages = [];
            if (!empty($offer['images']) && is_array($offer['images'])) {
                $yujuImages = $this->normalizeImageList($offer['images']);
            }
            $detail['ps_images_count'] = $psImgCount;
            $detail['yuju_images_count'] = count($yujuImages);

            if ($psImgCount !== count($yujuImages)) {
                $diffs[] = [
                    'field' => 'images',
                    'yuju' => count($yujuImages),
                    'prestashop' => $psImgCount,
                ];
                // Solo construir URLs si hay que empujar a Yuju
                if ($applyFixes && $psImgCount > 0) {
                    $updatePayload['images'] = $this->getPrestaShopImageUrlsFast($idProduct, $idLang, $ctx);
                }
            }
        }

        if (empty($diffs)) {
            $detail['result'] = 'matched';
            $detail['message'] = 'Sin diferencias';
            return $detail;
        }

        $detail['diffs_json'] = json_encode($diffs, JSON_UNESCAPED_UNICODE);

        if (!$applyFixes) {
            $detail['result'] = 'diff_found';
            $detail['message'] = 'Diferencia detectada: ' . implode(', ', array_column($diffs, 'field'));
            $this->appendPriceSecurityNote($detail);
            return $detail;
        }

        if (!$yujuId) {
            $detail['result'] = 'diff_error';
            $detail['message'] = 'Hay diferencias pero falta ID de Yuju para corregir';
            $detail['error_detail'] = ['type' => 'missing_yuju_id'];
            $this->appendPriceSecurityNote($detail);
            return $detail;
        }
        if (empty($updatePayload)) {
            if (!empty($detail['price_update_blocked'])) {
                $detail['result'] = 'diff_found';
                $detail['message'] = self::PRICE_SECURITY_MSG;
                return $detail;
            }
            $detail['result'] = 'diff_error';
            $detail['message'] = 'Hay diferencias pero no hay payload de corrección';
            $detail['error_detail'] = ['type' => 'empty_payload'];
            return $detail;
        }

        // No llamar API aquí: processChunkInner hace mass-update (stock/precio) o PUT (imágenes)
        $detail['_fix_payload'] = $updatePayload;
        $detail['result'] = 'diff_found';
        $detail['message'] = 'Pendiente corrección en Yuju: ' . implode(', ', array_keys($updatePayload));
        $this->appendPriceSecurityNote($detail);

        return $detail;
    }

    /**
     * Bloquea envío de precio si es 0 o el cambio relativo vs Yuju supera 50%.
     *
     * @param float $psPrice
     * @param float $yujuPrice
     *
     * @return bool
     */
    protected function isAbruptPriceChangeBlocked($psPrice, $yujuPrice)
    {
        $psPrice = (float) $psPrice;
        $yujuPrice = (float) $yujuPrice;
        if ($psPrice <= 0.0 || $yujuPrice <= 0.0) {
            return true;
        }

        return (abs($psPrice - $yujuPrice) / $yujuPrice) > 0.5;
    }

    /**
     * Añade al message (tooltip de estado) la nota de seguridad de precio.
     *
     * @param array $detail
     */
    protected function appendPriceSecurityNote(array &$detail)
    {
        if (empty($detail['price_update_blocked'])) {
            return;
        }
        $note = self::PRICE_SECURITY_MSG;
        $current = trim((string) ($detail['message'] ?? ''));
        if ($current === '' || stripos($current, $note) !== false) {
            $detail['message'] = $current !== '' ? $current : $note;
            return;
        }
        $detail['message'] = $current . ' · ' . $note;
    }

    /**
     * Precarga mapas SKU/stock/precio/imágenes para un lote.
     *
     * @param array $slice
     * @param int $idLang
     * @param int $idShop
     *
     * @return array
     */
    protected function preloadProductContext(array $slice, $idLang, $idShop)
    {
        $skus = [];
        $yujuIds = [];
        foreach ($slice as $offer) {
            if (!empty($offer['sku'])) {
                $skus[] = (string) $offer['sku'];
            }
            if (!empty($offer['sku_simple'])) {
                $skus[] = (string) $offer['sku_simple'];
            }
            if (!empty($offer['id'])) {
                $yujuIds[] = (string) $offer['id'];
            }
        }
        $skus = array_values(array_unique(array_filter($skus)));
        $yujuIds = array_values(array_unique(array_filter($yujuIds)));

        $ctx = [
            'sku_map' => [],
            'attr_map' => [],
            'yuju_map' => [],
            'ps_yuju_map' => [],
            'stocks' => [],
            'prices' => [],
            'names' => [],
            'image_counts' => [],
            'link_rewrites' => [],
        ];

        if (!empty($skus)) {
            $in = implode(',', array_map(static function ($s) {
                return '\'' . pSQL($s) . '\'';
            }, $skus));

            $rows = Db::getInstance()->executeS(
                'SELECT id_product, reference, price FROM `' . _DB_PREFIX_ . 'product`
                 WHERE reference IN (' . $in . ')'
            );
            if (is_array($rows)) {
                foreach ($rows as $r) {
                    $ctx['sku_map'][$r['reference']] = (int) $r['id_product'];
                    $ctx['prices'][(int) $r['id_product']] = (float) $r['price'];
                }
            }

            $rows = Db::getInstance()->executeS(
                'SELECT id_product, id_product_attribute, reference FROM `' . _DB_PREFIX_ . 'product_attribute`
                 WHERE reference IN (' . $in . ') ORDER BY id_product_attribute ASC'
            );
            if (is_array($rows)) {
                foreach ($rows as $r) {
                    if (!isset($ctx['sku_map'][$r['reference']])) {
                        $ctx['sku_map'][$r['reference']] = (int) $r['id_product'];
                    }
                    // Combinación del SKU, para calcular el precio mapeado igual que al enviar.
                    if (!isset($ctx['attr_map'][$r['reference']])) {
                        $ctx['attr_map'][$r['reference']] = (int) $r['id_product_attribute'];
                    }
                }
            }
        }

        if (!empty($yujuIds)) {
            $in = implode(',', array_map(static function ($s) {
                return '\'' . pSQL($s) . '\'';
            }, $yujuIds));
            $rows = Db::getInstance()->executeS(
                'SELECT prestashop_product_id, yuju_product_id FROM `' . _DB_PREFIX_ . 'yuju_product_status`
                 WHERE yuju_product_id IN (' . $in . ')'
            );
            if (is_array($rows)) {
                foreach ($rows as $r) {
                    $ctx['yuju_map'][(string) $r['yuju_product_id']] = (int) $r['prestashop_product_id'];
                    $ctx['ps_yuju_map'][(int) $r['prestashop_product_id']] = (string) $r['yuju_product_id'];
                }
            }
        }

        $productIds = array_values(array_unique(array_filter(array_merge(
            array_values($ctx['sku_map']),
            array_values($ctx['yuju_map'])
        ))));

        if (empty($productIds)) {
            return $ctx;
        }

        $idList = implode(',', array_map('intval', $productIds));

        // Precios faltantes
        $rows = Db::getInstance()->executeS(
            'SELECT id_product, price FROM `' . _DB_PREFIX_ . 'product` WHERE id_product IN (' . $idList . ')'
        );
        if (is_array($rows)) {
            foreach ($rows as $r) {
                $ctx['prices'][(int) $r['id_product']] = (float) $r['price'];
            }
        }

        // Stock (producto sin combinación)
        $rows = Db::getInstance()->executeS(
            'SELECT id_product, SUM(quantity) AS qty FROM `' . _DB_PREFIX_ . 'stock_available`
             WHERE id_product IN (' . $idList . ') AND id_product_attribute = 0
             GROUP BY id_product'
        );
        if (is_array($rows)) {
            foreach ($rows as $r) {
                $ctx['stocks'][(int) $r['id_product']] = (int) $r['qty'];
            }
        }

        // Nombres
        $rows = Db::getInstance()->executeS(
            'SELECT id_product, name, link_rewrite FROM `' . _DB_PREFIX_ . 'product_lang`
             WHERE id_product IN (' . $idList . ') AND id_lang = ' . (int) $idLang
        );
        if (is_array($rows)) {
            foreach ($rows as $r) {
                $ctx['names'][(int) $r['id_product']] = (string) $r['name'];
                $ctx['link_rewrites'][(int) $r['id_product']] = (string) $r['link_rewrite'];
            }
        }

        // Conteo de imágenes (rápido)
        $rows = Db::getInstance()->executeS(
            'SELECT id_product, COUNT(*) AS c FROM `' . _DB_PREFIX_ . 'image`
             WHERE id_product IN (' . $idList . ')
             GROUP BY id_product'
        );
        if (is_array($rows)) {
            foreach ($rows as $r) {
                $ctx['image_counts'][(int) $r['id_product']] = (int) $r['c'];
            }
        }

        // Mapeo PS→Yuju restante
        $rows = Db::getInstance()->executeS(
            'SELECT prestashop_product_id, yuju_product_id FROM `' . _DB_PREFIX_ . 'yuju_product_status`
             WHERE prestashop_product_id IN (' . $idList . ')
               AND yuju_product_id IS NOT NULL AND yuju_product_id != \'\''
        );
        if (is_array($rows)) {
            foreach ($rows as $r) {
                $ctx['ps_yuju_map'][(int) $r['prestashop_product_id']] = (string) $r['yuju_product_id'];
            }
        }

        return $ctx;
    }

    /**
     * @param int $idProduct
     * @param int $idLang
     * @param array $ctx
     *
     * @return string[]
     */
    protected function getPrestaShopImageUrlsFast($idProduct, $idLang, array $ctx)
    {
        $images = Image::getImages($idLang, $idProduct);
        if (empty($images)) {
            return [];
        }
        $linkRewrite = $ctx['link_rewrites'][$idProduct] ?? 'product';
        $link = Context::getContext()->link;
        $urls = [];
        foreach ($images as $image) {
            $urls[] = $link->getImageLink($linkRewrite, $image['id_image'], 'large_default');
        }

        return $urls;
    }

    protected function insertDetailsBatch(array $details)
    {
        if (empty($details)) {
            return;
        }

        // Un detalle se identifica por ejecución + SKU (y, como respaldo, producto PS).
        // Si el mismo reporte se reanaliza, actualizamos la fila existente conservando su ID
        // en vez de insertar otra copia. Las filas sin SKU no se pueden reconciliar con seguridad.
        foreach ($details as $detail) {
            $existingId = 0;
            $runId = (int) ($detail['id_audit_run'] ?? 0);
            $sku = trim((string) ($detail['sku'] ?? ''));
            $productId = isset($detail['prestashop_product_id']) ? (int) $detail['prestashop_product_id'] : 0;

            if ($runId > 0 && $sku !== '') {
                $existingId = (int) Db::getInstance()->getValue(
                    'SELECT id FROM `' . _DB_PREFIX_ . 'yuju_audit_run_details`
                     WHERE id_audit_run = ' . $runId . '
                       AND sku = \'' . pSQL($sku) . '\'
                     ORDER BY id ASC'
                );
            }
            if ($existingId <= 0 && $runId > 0 && $productId > 0) {
                $existingId = (int) Db::getInstance()->getValue(
                    'SELECT id FROM `' . _DB_PREFIX_ . 'yuju_audit_run_details`
                     WHERE id_audit_run = ' . $runId . '
                       AND prestashop_product_id = ' . $productId . '
                       AND (sku IS NULL OR sku = \'\')
                     ORDER BY id ASC'
                );
            }

            if ($existingId > 0) {
                $row = [
                    'prestashop_product_id' => $detail['prestashop_product_id'] !== null ? (int) $detail['prestashop_product_id'] : null,
                    'yuju_product_id' => $detail['yuju_product_id'] !== null ? pSQL($detail['yuju_product_id']) : null,
                    'sku' => $detail['sku'] !== null ? pSQL($detail['sku']) : null,
                    'product_name' => !empty($detail['product_name']) ? pSQL($detail['product_name']) : null,
                    'ps_stock' => $detail['ps_stock'] !== null ? (int) $detail['ps_stock'] : null,
                    'yuju_stock' => $detail['yuju_stock'] !== null ? (int) $detail['yuju_stock'] : null,
                    'ps_price' => $detail['ps_price'] !== null ? (float) $detail['ps_price'] : null,
                    'yuju_price' => $detail['yuju_price'] !== null ? (float) $detail['yuju_price'] : null,
                    'ps_images_count' => $detail['ps_images_count'] !== null ? (int) $detail['ps_images_count'] : null,
                    'yuju_images_count' => $detail['yuju_images_count'] !== null ? (int) $detail['yuju_images_count'] : null,
                    'diffs_json' => $detail['diffs_json'] !== null ? pSQL($detail['diffs_json'], true) : null,
                    'result' => pSQL($detail['result']),
                    'message' => pSQL($detail['message'], true),
                ];
                foreach ($row as $key => $value) {
                    if ($value === null) {
                        unset($row[$key]);
                    }
                }
                Db::getInstance()->update(
                    'yuju_audit_run_details',
                    $row,
                    'id = ' . $existingId
                );
            } else {
                $this->insertDetail($detail);
            }
        }
    }

    protected function insertDetail(array $detail)
    {
        $row = [
            'id_audit_run' => (int) $detail['id_audit_run'],
            'prestashop_product_id' => $detail['prestashop_product_id'] !== null ? (int) $detail['prestashop_product_id'] : null,
            'yuju_product_id' => $detail['yuju_product_id'] !== null ? pSQL($detail['yuju_product_id']) : null,
            'sku' => $detail['sku'] !== null ? pSQL($detail['sku']) : null,
            'product_name' => !empty($detail['product_name']) ? pSQL($detail['product_name']) : null,
            'ps_stock' => $detail['ps_stock'] !== null ? (int) $detail['ps_stock'] : null,
            'yuju_stock' => $detail['yuju_stock'] !== null ? (int) $detail['yuju_stock'] : null,
            'ps_price' => $detail['ps_price'] !== null ? (float) $detail['ps_price'] : null,
            'yuju_price' => $detail['yuju_price'] !== null ? (float) $detail['yuju_price'] : null,
            'ps_images_count' => $detail['ps_images_count'] !== null ? (int) $detail['ps_images_count'] : null,
            'yuju_images_count' => $detail['yuju_images_count'] !== null ? (int) $detail['yuju_images_count'] : null,
            'diffs_json' => $detail['diffs_json'] !== null ? pSQL($detail['diffs_json'], true) : null,
            'result' => pSQL($detail['result']),
            'message' => pSQL($detail['message'], true),
            'created_at' => date('Y-m-d H:i:s'),
        ];

        foreach ($row as $k => $v) {
            if ($v === null) {
                unset($row[$k]);
            }
        }

        Db::getInstance()->insert('yuju_audit_run_details', $row);
    }

    protected function formatRowForUi(array $detail)
    {
        $diffs = [];
        $errorDetail = $detail['error_detail'] ?? null;
        if (!empty($detail['diffs_json'])) {
            $decoded = json_decode($detail['diffs_json'], true);
            if (is_array($decoded)) {
                $clean = [];
                foreach ($decoded as $d) {
                    if (isset($d['_error'])) {
                        $errorDetail = $d['_error'];
                        continue;
                    }
                    $clean[] = $d;
                }
                $diffs = $clean;
            }
        }

        return [
            'sku' => $detail['sku'],
            'sku_simple' => $detail['sku_simple'] ?? null,
            'parent_id' => $detail['parent_id'] ?? null,
            'product_name' => $detail['product_name'] ?? '',
            'prestashop_product_id' => $detail['prestashop_product_id'],
            'yuju_product_id' => $detail['yuju_product_id'],
            'group_key' => $this->buildUiGroupKey($detail),
            'is_variation' => $this->isVariationDetail($detail),
            'result' => $detail['result'],
            'message' => $detail['message'],
            'ps_stock' => $detail['ps_stock'],
            'yuju_stock' => $detail['yuju_stock'],
            'ps_price' => $detail['ps_price'],
            'yuju_price' => $detail['yuju_price'],
            'ps_images_count' => $detail['ps_images_count'],
            'yuju_images_count' => $detail['yuju_images_count'],
            'diffs' => $diffs,
            'error_detail' => $errorDetail,
        ];
    }

    /**
     * Clave para agrupar variaciones bajo el mismo producto padre en la UI.
     *
     * @param array $detail
     *
     * @return string
     */
    protected function buildUiGroupKey(array $detail)
    {
        if (!empty($detail['prestashop_product_id'])) {
            return 'ps:' . (int) $detail['prestashop_product_id'];
        }
        if (!empty($detail['parent_id'])) {
            return 'yuju:' . (string) $detail['parent_id'];
        }
        if (!empty($detail['sku_simple'])) {
            return 'simple:' . (string) $detail['sku_simple'];
        }
        if (!empty($detail['sku'])) {
            return 'sku:' . (string) $detail['sku'];
        }

        return 'row:' . md5(json_encode([
            $detail['yuju_product_id'] ?? '',
            $detail['message'] ?? '',
        ]));
    }

    /**
     * @param array $detail
     *
     * @return bool
     */
    protected function isVariationDetail(array $detail)
    {
        if (!empty($detail['parent_id'])) {
            return true;
        }
        $sku = isset($detail['sku']) ? (string) $detail['sku'] : '';
        $simple = isset($detail['sku_simple']) ? (string) $detail['sku_simple'] : '';
        if ($sku !== '' && $simple !== '' && $sku !== $simple) {
            return true;
        }

        return false;
    }

    protected function failRun($runId, $message)
    {
        $run = $this->getRun((int) $runId);
        $now = date('Y-m-d H:i:s');
        Db::getInstance()->update('yuju_audit_runs', [
            'status' => 'failed',
            'error_message' => pSQL($message),
            'finished_at' => pSQL($now),
            'duration_seconds' => (int) $this->computeDurationSeconds(
                $run ? $run['started_at'] : $now,
                $now,
                $run ?: []
            ),
            'updated_at' => pSQL($now),
        ], 'id = ' . (int) $runId);
        $this->cleanupRunOffers((int) $runId);
    }

    protected function computeDurationSeconds($startedAt, $endedAt, $run = [])
    {
        if (empty($startedAt)) {
            return 0;
        }
        $start = strtotime($startedAt);
        $end = strtotime($endedAt);
        if (!$start || !$end) {
            return 0;
        }
        $raw = max(0, $end - $start);
        $summary = [];
        if (!empty($run['summary_json'])) {
            $decoded = json_decode($run['summary_json'], true);
            if (is_array($decoded)) {
                $summary = $decoded;
            }
        }
        $pauseAccum = (int) ($summary['pause_accum'] ?? 0);
        if (!empty($summary['paused_at'])) {
            $pauseAccum += max(0, time() - strtotime($summary['paused_at']));
        }

        return max(0, $raw - $pauseAccum);
    }

    protected function formatDuration($seconds)
    {
        $seconds = max(0, (int) $seconds);
        $h = floor($seconds / 3600);
        $m = floor(($seconds % 3600) / 60);
        $s = $seconds % 60;
        if ($h > 0) {
            return $h . 'h ' . $m . 'm ' . str_pad((string) $s, 2, '0', STR_PAD_LEFT) . 's';
        }

        return $m . 'm ' . str_pad((string) $s, 2, '0', STR_PAD_LEFT) . 's';
    }

    protected function getRunMetaPath($runId)
    {
        return $this->cacheDir . 'audit_run_' . (int) $runId . '_meta.json';
    }

    protected function getRunOffersPath($runId)
    {
        // Legacy JSON monolítico (compat)
        return $this->cacheDir . 'audit_run_' . (int) $runId . '_offers.json';
    }

    protected function getRunOffersJsonlPath($runId)
    {
        return $this->cacheDir . 'audit_run_' . (int) $runId . '_offers.jsonl';
    }

    protected function writeRunOffersJsonl($runId, array $offers, array $meta)
    {
        $jsonl = $this->getRunOffersJsonlPath($runId);
        $fh = fopen($jsonl, 'wb');
        if ($fh) {
            foreach ($offers as $offer) {
                fwrite($fh, json_encode($offer, JSON_UNESCAPED_UNICODE) . "\n");
            }
            fclose($fh);
        }
        $meta['format'] = 'jsonl';
        $meta['total'] = count($offers);
        file_put_contents($this->getRunMetaPath($runId), json_encode($meta, JSON_UNESCAPED_UNICODE));
    }

    protected function readRunMeta($runId)
    {
        $metaPath = $this->getRunMetaPath($runId);
        if (file_exists($metaPath)) {
            $meta = json_decode(file_get_contents($metaPath), true);
            if (is_array($meta)) {
                return $meta;
            }
        }

        // Compat con formato antiguo (JSON único con offers[])
        $legacy = $this->getRunOffersPath($runId);
        if (file_exists($legacy)) {
            $data = json_decode(file_get_contents($legacy), true);
            if (is_array($data)) {
                if (isset($data['offers']) && is_array($data['offers'])) {
                    return [
                        'apply_fixes' => !empty($data['apply_fixes']),
                        'report_id' => $data['report_id'] ?? null,
                        'format' => 'legacy_json',
                    ];
                }

                return ['apply_fixes' => true, 'format' => 'legacy_list'];
            }
        }

        return null;
    }

    /**
     * Lee solo un slice del JSONL (o legacy) sin cargar todo en memoria.
     *
     * @param int $runId
     * @param int $offset
     * @param int $limit
     * @param array $meta
     *
     * @return array|null {slice: array, cursor_byte?: int}
     */
    protected function readOffersSlice($runId, $offset, $limit, array $meta = [])
    {
        $jsonl = $this->getRunOffersJsonlPath($runId);
        if (file_exists($jsonl)) {
            $slice = [];
            $fh = fopen($jsonl, 'rb');
            if (!$fh) {
                return null;
            }

            $cursorByte = isset($meta['cursor_byte']) ? (int) $meta['cursor_byte'] : 0;
            $cursorLine = isset($meta['cursor_line']) ? (int) $meta['cursor_line'] : 0;

            if ($cursorByte > 0 && $cursorLine === $offset) {
                fseek($fh, $cursorByte);
            } else {
                // Re-sincronizar desde inicio hasta offset (raro: resume tras falla)
                $i = 0;
                while ($i < $offset && ($line = fgets($fh)) !== false) {
                    if (trim($line) === '') {
                        continue;
                    }
                    ++$i;
                }
            }

            while (count($slice) < $limit && ($line = fgets($fh)) !== false) {
                if (trim($line) === '') {
                    continue;
                }
                $row = json_decode($line, true);
                if (is_array($row)) {
                    $slice[] = $row;
                }
            }
            $newCursor = ftell($fh);
            fclose($fh);

            return ['slice' => $slice, 'cursor_byte' => (int) $newCursor];
        }

        // Legacy: parse completo una vez (solo runs antiguos)
        $legacy = $this->getRunOffersPath($runId);
        if (!file_exists($legacy)) {
            return null;
        }
        $data = json_decode(file_get_contents($legacy), true);
        if (!is_array($data)) {
            return null;
        }
        $offers = isset($data['offers']) && is_array($data['offers']) ? $data['offers'] : $data;

        return ['slice' => array_slice($offers, $offset, $limit)];
    }

    protected function cleanupRunOffers($runId)
    {
        foreach ([
            $this->getRunOffersPath($runId),
            $this->getRunOffersJsonlPath($runId),
            $this->getRunMetaPath($runId),
        ] as $path) {
            if (file_exists($path)) {
                @unlink($path);
            }
        }
    }
}
