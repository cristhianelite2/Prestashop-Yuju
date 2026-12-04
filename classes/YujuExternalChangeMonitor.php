<?php
/**
 * Monitoreo de cambios externos (p. ej. actualizaciones por Excel / importadores).
 *
 * Los webhooks y hooks de PrestaShop no se disparan cuando un producto se modifica
 * por importación masiva o SQL directo. Este monitor, cada N minutos:
 *   1. toma solo los productos cuyo date_upd cae dentro de la ventana revisada;
 *   2. compara stock y precio actuales contra el último valor enviado a Yuju
 *      (yuju_product_status.last_sync_data);
 *   3. envía únicamente lo que cambió mediante una tarea masiva de ofertas
 *      (POST products-offer), que aparece en Logs → "Estado de tareas masivas de
 *      ofertas Yuju" marcada con source = external_monitor.
 *
 * La revisión por ventana se basa en product.date_upd / product_shop.date_upd. Los
 * cambios por SQL directo que no tocan esa fecha los capturan los triggers de BD
 * (YujuDbTriggers) y se envían con runTriggerChanges().
 */
require_once dirname(__FILE__) . '/YujuShopStock.php';
require_once dirname(__FILE__) . '/YujuDbTriggers.php';

class YujuExternalChangeMonitor extends YujuOfferAuditor
{
    const SOURCE = 'external_monitor';
    const SOURCE_LABEL = 'Monitoreo de cambios externos';
    const MIN_INTERVAL_MINUTES = 5;
    const MAX_INTERVAL_MINUTES = 10080;
    const MAX_LOOKBACK_SECONDS = 604800; // 7 días
    const OVERLAP_SECONDS = 120;
    const CHUNK_SIZE = 1000;
    const PRICE_EPSILON = 0.005;

    public static function isEnabled()
    {
        return (int) YujuConfig::get('YUJU_EXT_MONITOR_ENABLED', 0) === 1;
    }

    public static function getIntervalMinutes()
    {
        $minutes = (int) YujuConfig::get('YUJU_EXT_MONITOR_INTERVAL', 60);
        if ($minutes <= 0) {
            $minutes = 60;
        }

        return max(self::MIN_INTERVAL_MINUTES, min(self::MAX_INTERVAL_MINUTES, $minutes));
    }

    /**
     * ¿Corresponde ejecutar el monitor ahora según el intervalo configurado?
     */
    public static function isMonitorDue()
    {
        if (!self::isEnabled()) {
            return false;
        }
        $last = (string) YujuConfig::get('YUJU_EXT_MONITOR_LAST_RUN_AT', '');
        if ($last === '') {
            return true;
        }
        $ts = strtotime($last);
        if ($ts === false) {
            return true;
        }

        return (time() - $ts) >= (self::getIntervalMinutes() * 60);
    }

    /**
     * Ejecuta una revisión.
     *
     * @param bool $force Ignora el intervalo y el interruptor de habilitado.
     *
     * @return array<string,mixed>
     */
    public function runCheck($force = false)
    {
        $logger = new YujuLogger();
        $summary = [
            'success' => true,
            'message' => '',
            'window_from' => '',
            'window_to' => '',
            'candidates' => 0,
            'compared' => 0,
            'changed' => 0,
            'submitted' => 0,
            'failed' => 0,
            'skipped' => 0,
            'task_ids' => [],
        ];

        if (!$force && !self::isEnabled()) {
            $summary['message'] = 'Monitoreo de cambios externos deshabilitado.';

            return $summary;
        }

        $lockPath = dirname(__FILE__) . '/../cache/yuju_external_monitor.lock';
        $lock = @fopen($lockPath, 'c');
        if (!$lock || !@flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            $summary['message'] = 'Ya hay una revisión del monitor en ejecución.';

            return $summary;
        }

        try {
            return $this->runLocked($summary, $logger);
        } catch (Throwable $e) {
            $logger->error('Monitoreo de cambios externos: ' . $e->getMessage());
            $summary['success'] = false;
            $summary['message'] = 'Error: ' . $e->getMessage();

            return $summary;
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * @param array<string,mixed> $summary
     *
     * @return array<string,mixed>
     */
    protected function runLocked(array $summary, YujuLogger $logger)
    {
        $runStartTs = time();
        $runStart = date('Y-m-d H:i:s', $runStartTs);
        $intervalSeconds = self::getIntervalMinutes() * 60;

        $lastRun = (string) YujuConfig::get('YUJU_EXT_MONITOR_LAST_RUN_AT', '');
        $lastTs = $lastRun !== '' ? strtotime($lastRun) : false;
        $sinceTs = $lastTs !== false
            ? $lastTs - self::OVERLAP_SECONDS
            : $runStartTs - $intervalSeconds;
        $sinceTs = max($sinceTs, $runStartTs - self::MAX_LOOKBACK_SECONDS);
        $since = date('Y-m-d H:i:s', $sinceTs);
        $summary['window_from'] = $since;
        $summary['window_to'] = $runStart;

        $idShop = YujuShopStock::getShopId();
        $idLang = (int) Configuration::get('PS_LANG_DEFAULT');
        $sendStock = (string) YujuConfig::get('YUJU_SYNC_STOCK', 1) !== '0';
        $sendPrice = (string) YujuConfig::get('YUJU_SYNC_PRICES', 1) !== '0';

        if (!$sendStock && !$sendPrice) {
            YujuConfig::set('YUJU_EXT_MONITOR_LAST_RUN_AT', $runStart, 'string');
            $summary['message'] = 'Sincronizar precios y stock están deshabilitados; no hay nada que comparar.';

            return $summary;
        }

        // 1) Productos modificados dentro de la ventana.
        $productIds = array_map('intval', array_column(Db::getInstance()->executeS(
            'SELECT DISTINCT p.id_product
             FROM `' . _DB_PREFIX_ . 'product` p
             LEFT JOIN `' . _DB_PREFIX_ . 'product_shop` ps
                    ON ps.id_product = p.id_product AND ps.id_shop = ' . (int) $idShop . '
             WHERE p.date_upd >= \'' . pSQL($since) . '\' OR ps.date_upd >= \'' . pSQL($since) . '\''
        ) ?: [], 'id_product'));
        $summary['candidates'] = count($productIds);

        $offers = [];     // sku => ['sku', 'stock'?, 'price'?]
        $changes = [];    // sku => detalle de diferencias
        $targets = [];    // sku => ['id_product','id_product_attribute']
        $skipped = [];

        foreach (array_chunk($productIds, 500) as $idsChunk) {
            $this->collectChanges($idsChunk, $idShop, $idLang, $sendStock, $sendPrice, $offers, $changes, $targets, $skipped, $summary);
        }

        $summary['changed'] = count($offers);
        $summary['skipped'] = count($skipped);

        // 2) Enviar solo las diferencias en tareas masivas marcadas como monitoreo externo.
        $submittedAny = $this->submitDifferences($offers, $changes, $targets, [
            'window_from' => $since,
            'window_to' => $runStart,
            'interval_minutes' => self::getIntervalMinutes(),
            'candidates' => $summary['candidates'],
            'skipped' => $skipped,
        ], $summary, $logger);

        // 3) Avanzar la ventana, salvo que todo el envío haya fallado (se reintenta).
        $totalFailure = $summary['changed'] > 0 && !$submittedAny;
        if (!$totalFailure) {
            YujuConfig::set('YUJU_EXT_MONITOR_LAST_RUN_AT', $runStart, 'string');
        } else {
            $summary['success'] = false;
        }

        $summary['message'] = sprintf(
            'Monitoreo externo (%s → %s): %d producto(s) modificado(s), %d SKU con diferencias, %d enviados, %d con error, %d omitidos%s.',
            $since,
            $runStart,
            $summary['candidates'],
            $summary['changed'],
            $summary['submitted'],
            $summary['failed'],
            $summary['skipped'],
            !empty($summary['task_ids']) ? '. Tareas Yuju: ' . implode(', ', $summary['task_ids']) : ''
        );
        $logger->info($summary['message'], ['skipped_detail' => array_slice($skipped, 0, 50)]);

        return $summary;
    }

    /**
     * Envía a Yuju los cambios de stock/precio registrados por los triggers de BD.
     * El stock solo cuenta si cambió en la tienda conectada.
     *
     * @return array<string,mixed>
     */
    public function runTriggerChanges()
    {
        $logger = new YujuLogger();
        $summary = [
            'success' => true,
            'message' => '',
            'candidates' => 0,
            'compared' => 0,
            'changed' => 0,
            'submitted' => 0,
            'failed' => 0,
            'skipped' => 0,
            'task_ids' => [],
        ];

        $lock = @fopen(dirname(__FILE__) . '/../cache/yuju_external_monitor.lock', 'c');
        if (!$lock || !@flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            $summary['message'] = 'Ya hay una revisión de cambios en ejecución.';

            return $summary;
        }

        try {
            $rows = YujuDbTriggers::getPending();
            if (empty($rows)) {
                $summary['message'] = 'Sin cambios de stock o precio registrados por la base de datos.';

                return $summary;
            }
            $sendStock = (string) YujuConfig::get('YUJU_SYNC_STOCK', 1) !== '0';
            $sendPrice = (string) YujuConfig::get('YUJU_SYNC_PRICES', 1) !== '0';
            $idShop = YujuShopStock::getShopId();

            $productIds = [];
            foreach ($rows as $row) {
                $stockHit = $sendStock && (int) $row['stock_changed'] === 1
                    && YujuShopStock::isConnectedShopRow($row['id_shop'], $row['id_shop_group']);
                // id_shop = 0 en precios específicos significa «todas las tiendas».
                $priceHit = $sendPrice && (int) $row['price_changed'] === 1
                    && in_array((int) $row['id_shop'], [0, $idShop], true);
                if ($stockHit || $priceHit) {
                    $productIds[(int) $row['id_product']] = (int) $row['id_product'];
                }
            }
            $summary['candidates'] = count($productIds);

            $offers = [];
            $changes = [];
            $targets = [];
            $skipped = [];
            $idLang = (int) Configuration::get('PS_LANG_DEFAULT');
            foreach (array_chunk(array_values($productIds), 500) as $idsChunk) {
                $this->collectChanges($idsChunk, $idShop, $idLang, $sendStock, $sendPrice, $offers, $changes, $targets, $skipped, $summary);
            }
            $summary['changed'] = count($offers);
            $summary['skipped'] = count($skipped);

            $submittedAny = $this->submitDifferences($offers, $changes, $targets, [
                'trigger' => 'database',
                'candidates' => $summary['candidates'],
                'skipped' => $skipped,
            ], $summary, $logger);

            // Si no se pudo enviar nada, los cambios quedan pendientes para reintentar.
            if ($summary['changed'] > 0 && !$submittedAny) {
                $summary['success'] = false;
            } else {
                YujuDbTriggers::acknowledge($rows);
            }

            $summary['message'] = sprintf(
                'Cambios en base de datos: %d producto(s), %d SKU con diferencias, %d enviados, %d con error, %d omitidos%s.',
                $summary['candidates'],
                $summary['changed'],
                $summary['submitted'],
                $summary['failed'],
                $summary['skipped'],
                !empty($summary['task_ids']) ? '. Tareas Yuju: ' . implode(', ', $summary['task_ids']) : ''
            );
            $logger->info($summary['message'], ['skipped_detail' => array_slice($skipped, 0, 50)]);

            return $summary;
        } catch (Throwable $e) {
            $logger->error('Cambios en base de datos: ' . $e->getMessage());
            $summary['success'] = false;
            $summary['message'] = 'Error: ' . $e->getMessage();

            return $summary;
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * @param array<string,mixed> $monitorInfo
     * @param array<string,mixed> $summary
     *
     * @return bool true si Yuju aceptó al menos una tarea
     */
    protected function submitDifferences(array $offers, array $changes, array $targets, array $monitorInfo, array &$summary, YujuLogger $logger)
    {
        $submittedAny = false;
        foreach (array_chunk($offers, self::CHUNK_SIZE, true) as $chunk) {
            $this->bulkSubmitCalls = 0;
            $this->bulkTaskExtra = [
                'source' => self::SOURCE,
                'source_label' => self::SOURCE_LABEL,
                'monitor' => $monitorInfo + ['changes' => array_intersect_key($changes, $chunk)],
            ];
            $result = $this->submitBulkOffersResiliently(array_values($chunk));
            $this->bulkTaskExtra = [];

            foreach ($result['tasks'] as $task) {
                $submittedAny = true;
                $summary['task_ids'][] = (string) $task['id_task'];
                $summary['submitted'] += count($task['offers']);
                $this->storeSentSnapshot($task['offers'], $targets);
            }
            foreach ($result['failed'] as $failedItem) {
                ++$summary['failed'];
                $logger->warning('Monitoreo externo: SKU no enviado', $failedItem);
            }
        }

        return $submittedAny;
    }

    /**
     * Compara un lote de productos contra su último snapshot enviado a Yuju.
     *
     * @param int[] $productIds
     */
    protected function collectChanges(
        array $productIds,
        $idShop,
        $idLang,
        $sendStock,
        $sendPrice,
        array &$offers,
        array &$changes,
        array &$targets,
        array &$skipped,
        array &$summary
    ) {
        if (empty($productIds)) {
            return;
        }
        $in = implode(',', array_map('intval', $productIds));

        // Filas vinculadas a Yuju (la última fila por entidad gana).
        $statusRows = Db::getInstance()->executeS(
            'SELECT id, prestashop_product_id, prestashop_product_attribute_id, last_sync_data
             FROM `' . _DB_PREFIX_ . 'yuju_product_status`
             WHERE prestashop_product_id IN (' . $in . ')
               AND yuju_product_id IS NOT NULL AND yuju_product_id <> \'\'
               AND sync_enabled = 1
               AND sync_status NOT IN (\'disabled\', \'deleting_in_yuju\')
             ORDER BY id ASC'
        ) ?: [];
        if (empty($statusRows)) {
            return;
        }
        $entities = [];
        foreach ($statusRows as $row) {
            $key = (int) $row['prestashop_product_id'] . ':' . (int) $row['prestashop_product_attribute_id'];
            $entities[$key] = $row;
        }

        // Referencias (SKU) de productos y combinaciones, y productos con combinaciones.
        $productRefs = [];
        foreach (Db::getInstance()->executeS(
            'SELECT id_product, reference FROM `' . _DB_PREFIX_ . 'product` WHERE id_product IN (' . $in . ')'
        ) ?: [] as $r) {
            $productRefs[(int) $r['id_product']] = trim((string) $r['reference']);
        }
        $attrRefs = [];
        $hasCombinations = [];
        foreach (Db::getInstance()->executeS(
            'SELECT id_product, id_product_attribute, reference FROM `' . _DB_PREFIX_ . 'product_attribute`
             WHERE id_product IN (' . $in . ')'
        ) ?: [] as $r) {
            $attrRefs[(int) $r['id_product_attribute']] = trim((string) $r['reference']);
            $hasCombinations[(int) $r['id_product']] = true;
        }

        foreach ($entities as $row) {
            $idProduct = (int) $row['prestashop_product_id'];
            $idAttr = max(0, (int) $row['prestashop_product_attribute_id']);

            // El producto padre con combinaciones no representa ninguna variación.
            if ($idAttr === 0 && !empty($hasCombinations[$idProduct])) {
                continue;
            }
            $sku = $idAttr > 0 ? ($attrRefs[$idAttr] ?? '') : ($productRefs[$idProduct] ?? '');
            if ($sku === '') {
                $skipped[] = ['id_product' => $idProduct, 'id_product_attribute' => $idAttr, 'reason' => 'Sin referencia (SKU) en PrestaShop.'];
                continue;
            }
            ++$summary['compared'];

            $old = json_decode((string) ($row['last_sync_data'] ?? ''), true);
            if (!is_array($old)) {
                $old = [];
            }
            $offer = ['sku' => $sku];
            $diff = ['id_product' => $idProduct, 'id_product_attribute' => $idAttr];

            if ($sendStock) {
                $stock = max(0, YujuShopStock::getQuantity($idProduct, $idAttr));
                $oldStock = isset($old['stock']) && is_numeric($old['stock']) ? (int) $old['stock'] : null;
                if ($oldStock === null || $oldStock !== $stock) {
                    $offer['stock'] = $stock;
                    $diff['stock'] = ['old' => $oldStock, 'new' => $stock];
                }
            }

            if ($sendPrice) {
                $price = $this->getMappedYujuPrice($idProduct, $idAttr, $idLang);
                $oldPrice = isset($old['price']) && is_numeric($old['price']) ? (float) $old['price'] : null;
                if ($price === null || $price <= 0) {
                    $skipped[] = ['sku' => $sku, 'reason' => 'Precio en PrestaShop no válido (≤ 0); precio omitido.'];
                } elseif ($oldPrice === null || $oldPrice <= 0) {
                    $skipped[] = ['sku' => $sku, 'reason' => 'Sin precio previo sincronizado para validar; precio omitido.'];
                } elseif (abs($price - $oldPrice) >= self::PRICE_EPSILON) {
                    if ($this->isAbruptPriceChangeBlocked($price, $oldPrice)) {
                        $skipped[] = ['sku' => $sku, 'reason' => self::PRICE_SECURITY_MSG . ' Precio omitido por seguridad.', 'old' => $oldPrice, 'new' => $price];
                    } else {
                        $offer['price'] = round((float) $price, 2);
                        $diff['price'] = ['old' => $oldPrice, 'new' => round((float) $price, 2)];
                    }
                }
            }

            if (count($offer) > 1) {
                // Un SKU repetido invalidaría todo el archivo JSONL.
                $offers[$sku] = $offer;
                $changes[$sku] = $diff;
                $targets[$sku] = ['id_product' => $idProduct, 'id_product_attribute' => $idAttr];
            }
        }
    }

    /**
     * Actualiza el snapshot local con lo enviado para que no se reenvíe en la próxima revisión.
     *
     * @param array<int,array<string,mixed>> $offers
     * @param array<string,array<string,int>> $targets
     */
    protected function storeSentSnapshot(array $offers, array $targets)
    {
        foreach ($offers as $offer) {
            $sku = (string) ($offer['sku'] ?? '');
            if ($sku === '' || !isset($targets[$sku])) {
                continue;
            }
            $idProduct = (int) $targets[$sku]['id_product'];
            $idAttr = (int) $targets[$sku]['id_product_attribute'];
            $where = 'prestashop_product_id = ' . $idProduct . ' AND ' . ($idAttr > 0
                ? 'prestashop_product_attribute_id = ' . $idAttr
                : '(prestashop_product_attribute_id IS NULL OR prestashop_product_attribute_id = 0)');
            $current = Db::getInstance()->getValue(
                'SELECT last_sync_data FROM `' . _DB_PREFIX_ . 'yuju_product_status` WHERE ' . $where . ' ORDER BY id DESC'
            );
            $snapshot = json_decode((string) $current, true);
            if (!is_array($snapshot)) {
                $snapshot = [];
            }
            foreach (['stock', 'price'] as $field) {
                if (array_key_exists($field, $offer)) {
                    $snapshot[$field] = $offer[$field];
                }
            }
            $snapshot['external_monitor_at'] = date('Y-m-d H:i:s');
            Db::getInstance()->update(
                'yuju_product_status',
                ['last_sync_data' => pSQL(json_encode($snapshot, JSON_UNESCAPED_UNICODE), true)],
                $where
            );
        }
    }
}
