<?php
require_once dirname(__FILE__) . '/../config/config.php';

/**
 * Stock de PrestaShop SIEMPRE de la tienda principal conectada a Yuju
 * (Configuración → «Seleccionar Tienda de PrestaShop»).
 *
 * En multitienda, leer stock sin id_shop depende del contexto (o suma tiendas).
 * Todo el módulo debe leer y descontar stock a través de esta clase.
 */
class YujuShopStock
{
    /** @var array<int,array<string,int>> */
    private static $shops = [];

    /**
     * Tienda conectada; si la configurada no existe, la tienda por defecto.
     */
    public static function getShopId()
    {
        $idShop = (int) YujuConfig::get('YUJU_PRESTASHOP_STORE_ID', 0);
        if ($idShop > 0 && self::loadShop($idShop) !== null) {
            return $idShop;
        }

        return (int) Configuration::get('PS_SHOP_DEFAULT');
    }

    /**
     * Stock disponible en la tienda conectada (id_product_attribute 0 = producto).
     */
    public static function getQuantity($idProduct, $idProductAttribute = 0)
    {
        return (int) StockAvailable::getQuantityAvailableByProduct(
            (int) $idProduct,
            max(0, (int) $idProductAttribute),
            self::getShopId()
        );
    }

    /**
     * Condición SQL sobre stock_available para la tienda conectada. Respeta el
     * stock compartido por grupo (PrestaShop lo guarda con id_shop = 0).
     *
     * @param string $alias Alias de la tabla stock_available, opcional.
     */
    public static function sqlRestriction($alias = '')
    {
        $prefix = $alias !== '' ? $alias . '.' : '';
        $target = self::getStockRowTarget();

        return ' AND ' . $prefix . 'id_shop = ' . $target['id_shop']
            . ' AND ' . $prefix . 'id_shop_group = ' . $target['id_shop_group'] . ' ';
    }

    /**
     * ¿La fila de stock_available (id_shop, id_shop_group) es la de la tienda conectada?
     */
    public static function isConnectedShopRow($idShop, $idShopGroup)
    {
        $target = self::getStockRowTarget();

        return (int) $idShop === $target['id_shop'] && (int) $idShopGroup === $target['id_shop_group'];
    }

    /**
     * @return array{id_shop:int,id_shop_group:int}
     */
    private static function getStockRowTarget()
    {
        $idShop = self::getShopId();
        $shop = self::loadShop($idShop);
        if ($shop !== null && $shop['share_stock']) {
            return ['id_shop' => 0, 'id_shop_group' => $shop['id_shop_group']];
        }

        return ['id_shop' => $idShop, 'id_shop_group' => 0];
    }

    private static function loadShop($idShop)
    {
        $idShop = (int) $idShop;
        if (!array_key_exists($idShop, self::$shops)) {
            $row = Db::getInstance()->getRow(
                'SELECT s.id_shop_group, g.share_stock
                 FROM `' . _DB_PREFIX_ . 'shop` s
                 INNER JOIN `' . _DB_PREFIX_ . 'shop_group` g ON g.id_shop_group = s.id_shop_group
                 WHERE s.deleted = 0 AND s.id_shop = ' . $idShop
            );
            self::$shops[$idShop] = $row
                ? ['id_shop_group' => (int) $row['id_shop_group'], 'share_stock' => (int) $row['share_stock']]
                : null;
        }

        return self::$shops[$idShop];
    }
}
