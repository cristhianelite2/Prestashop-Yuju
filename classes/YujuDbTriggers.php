<?php
require_once dirname(__FILE__) . '/../config/config.php';

/**
 * Triggers MySQL que registran en yuju_db_changes todo cambio de stock o precio,
 * venga de PrestaShop, de un importador o de SQL directo.
 *
 * Los triggers solo anotan (no leen configuración ni llaman a nada): el filtrado
 * por tienda conectada y el envío a Yuju los hace cron.php
 * (YujuExternalChangeMonitor::runTriggerChanges).
 */
class YujuDbTriggers
{
    const TABLE = 'yuju_db_changes';
    const CONFIG_KEY = 'YUJU_DB_TRIGGERS_ENABLED';

    public static function isEnabled()
    {
        return (int) YujuConfig::get(self::CONFIG_KEY, 1) === 1;
    }

    /**
     * Crea o elimina los triggers según el interruptor de configuración.
     *
     * @return array{success:bool,errors:string[]}
     */
    public static function sync()
    {
        return self::isEnabled() ? self::install() : self::uninstall();
    }

    /**
     * Crea la tabla y los triggers que falten. Si el servidor no permite crearlos
     * (privilegio TRIGGER, binlog sin SUPER…), devuelve el error sin lanzar.
     *
     * @return array{success:bool,errors:string[]}
     */
    public static function install()
    {
        $errors = [];
        if (!self::run(self::getTableSql(), $errors)) {
            // Sin la tabla, un trigger rompería las escrituras de PrestaShop.
            return ['success' => false, 'errors' => $errors];
        }

        $existing = self::getExistingTriggers();
        foreach (self::getDefinitions() as $name => $sql) {
            if (!isset($existing[$name])) {
                self::run($sql, $errors);
            }
        }

        return ['success' => empty($errors), 'errors' => $errors];
    }

    /**
     * Elimina los triggers (la tabla se conserva; ver dropTable()).
     *
     * @return array{success:bool,errors:string[]}
     */
    public static function uninstall()
    {
        $errors = [];
        // Solo los que existen: sin privilegio TRIGGER no hay nada que borrar ni error que dar.
        $names = array_intersect(array_keys(self::getDefinitions()), array_keys(self::getExistingTriggers()));
        foreach ($names as $name) {
            self::run('DROP TRIGGER IF EXISTS `' . $name . '`', $errors);
        }

        return ['success' => empty($errors), 'errors' => $errors];
    }

    /**
     * Solo al desinstalar: nunca borrar la tabla mientras quede algún trigger.
     */
    public static function dropTable()
    {
        $result = self::uninstall();
        if (!$result['success'] || count(self::getExistingTriggers()) > 0) {
            return false;
        }

        $errors = [];

        return self::run('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . self::TABLE . '`', $errors);
    }

    /**
     * @return array{installed:int,expected:int}
     */
    public static function getStatus()
    {
        $expected = array_keys(self::getDefinitions());

        return [
            'installed' => count(array_intersect($expected, array_keys(self::getExistingTriggers()))),
            'expected' => count($expected),
        ];
    }

    /**
     * Cambios pendientes, los más antiguos primero.
     *
     * @return array<int,array<string,string>>
     */
    public static function getPending($limit = 5000)
    {
        return Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '`
             ORDER BY changed_at ASC LIMIT ' . max(1, (int) $limit),
            true,
            false
        ) ?: [];
    }

    /**
     * Borra los cambios ya procesados. Si una fila volvió a cambiar mientras se
     * procesaba (version distinta), se conserva para la siguiente pasada.
     *
     * @param array<int,array<string,string>> $rows Filas devueltas por getPending()
     */
    public static function acknowledge(array $rows)
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            $conditions = [];
            foreach ($chunk as $r) {
                $conditions[] = '(id_product = ' . (int) $r['id_product']
                    . ' AND id_product_attribute = ' . (int) $r['id_product_attribute']
                    . ' AND id_shop = ' . (int) $r['id_shop']
                    . ' AND id_shop_group = ' . (int) $r['id_shop_group']
                    . ' AND version = ' . (int) $r['version'] . ')';
            }
            Db::getInstance()->execute(
                'DELETE FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE ' . implode(' OR ', $conditions)
            );
        }
    }

    private static function getTableSql()
    {
        return 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::TABLE . '` (
            `id_product` INT(11) UNSIGNED NOT NULL,
            `id_product_attribute` INT(11) UNSIGNED NOT NULL DEFAULT 0,
            `id_shop` INT(11) UNSIGNED NOT NULL DEFAULT 0,
            `id_shop_group` INT(11) UNSIGNED NOT NULL DEFAULT 0,
            `stock_changed` TINYINT(1) NOT NULL DEFAULT 0,
            `price_changed` TINYINT(1) NOT NULL DEFAULT 0,
            `version` INT(11) UNSIGNED NOT NULL DEFAULT 1,
            `changed_at` DATETIME NOT NULL,
            PRIMARY KEY (`id_product`, `id_product_attribute`, `id_shop`, `id_shop_group`),
            KEY `idx_changed_at` (`changed_at`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4';
    }

    /**
     * @return array<string,string> nombre => CREATE TRIGGER
     */
    private static function getDefinitions()
    {
        $p = _DB_PREFIX_;
        $triggers = [];

        $add = function ($suffix, $event, $table, $values, $flag, $condition) use (&$triggers, $p) {
            $name = $p . 'yuju_trg_' . $suffix;
            $triggers[$name] = 'CREATE TRIGGER `' . $name . '` AFTER ' . $event . ' ON `' . $p . $table . '`
                FOR EACH ROW
                INSERT INTO `' . $p . self::TABLE . '`
                    (id_product, id_product_attribute, id_shop, id_shop_group, ' . $flag . ', changed_at)
                SELECT ' . $values . ', 1, NOW() FROM DUAL WHERE ' . $condition . '
                ON DUPLICATE KEY UPDATE ' . $flag . ' = 1, version = version + 1, changed_at = NOW()';
        };

        $stockRow = 'NEW.id_product, NEW.id_product_attribute, NEW.id_shop, NEW.id_shop_group';
        $add('stock_ai', 'INSERT', 'stock_available', $stockRow, 'stock_changed', '1');
        $add('stock_au', 'UPDATE', 'stock_available', $stockRow, 'stock_changed', 'NOT (OLD.quantity <=> NEW.quantity)');

        $add(
            'price_au',
            'UPDATE',
            'product_shop',
            'NEW.id_product, 0, NEW.id_shop, 0',
            'price_changed',
            'NOT (OLD.price <=> NEW.price AND OLD.wholesale_price <=> NEW.wholesale_price
                AND OLD.ecotax <=> NEW.ecotax AND OLD.id_tax_rules_group <=> NEW.id_tax_rules_group)'
        );
        $add(
            'attr_price_au',
            'UPDATE',
            'product_attribute_shop',
            'NEW.id_product, NEW.id_product_attribute, NEW.id_shop, 0',
            'price_changed',
            'NOT (OLD.price <=> NEW.price AND OLD.wholesale_price <=> NEW.wholesale_price
                AND OLD.ecotax <=> NEW.ecotax)'
        );

        // Descuentos / precios específicos (id_product = 0 son reglas globales).
        foreach (['ai' => ['INSERT', 'NEW'], 'au' => ['UPDATE', 'NEW'], 'ad' => ['DELETE', 'OLD']] as $suffix => $def) {
            list($event, $row) = $def;
            $add(
                'sprice_' . $suffix,
                $event,
                'specific_price',
                $row . '.id_product, ' . $row . '.id_product_attribute, ' . $row . '.id_shop, 0',
                'price_changed',
                $row . '.id_product > 0'
            );
        }

        return $triggers;
    }

    /**
     * @return array<string,bool>
     */
    private static function getExistingTriggers()
    {
        $names = [];
        $rows = Db::getInstance()->executeS(
            'SELECT TRIGGER_NAME AS name FROM information_schema.TRIGGERS
             WHERE TRIGGER_SCHEMA = DATABASE()
               AND TRIGGER_NAME LIKE \'' . pSQL(str_replace('_', '\\_', _DB_PREFIX_ . 'yuju_trg_')) . '%\'',
            true,
            false
        ) ?: [];
        foreach ($rows as $row) {
            $names[$row['name']] = true;
        }

        return $names;
    }

    private static function run($sql, array &$errors)
    {
        try {
            if (Db::getInstance()->execute($sql)) {
                return true;
            }
            $errors[] = (string) Db::getInstance()->getMsgError();
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }

        return false;
    }
}
