<?php
require_once dirname(__FILE__) . '/YujuShopStock.php';

/**
 * Precio y contexto de la tienda conectada a Yuju (la misma que usa YujuShopStock).
 *
 * En cron, webhooks o «todas las tiendas», PrestaShop usa la tienda por defecto:
 * todo precio enviado a Yuju y toda orden creada deben pasar por aquí.
 */
class YujuConnectedShop
{
    /**
     * Producto con los campos (precio, etc.) de la tienda conectada.
     */
    public static function loadProduct($idProduct, $idLang = null)
    {
        return new Product((int) $idProduct, false, $idLang ? (int) $idLang : null, YujuShopStock::getShopId());
    }

    /**
     * Product::getPriceStatic calculado en la tienda conectada (2 decimales).
     */
    public static function getPrice($idProduct, $useTax, $idProductAttribute = null, $useReduction = true)
    {
        $context = Context::getContext()->cloneContext();
        $context->shop = new Shop(YujuShopStock::getShopId());
        $specificPrice = null;

        return Product::getPriceStatic(
            (int) $idProduct,
            (bool) $useTax,
            $idProductAttribute ? (int) $idProductAttribute : null,
            2,
            null,
            false,
            (bool) $useReduction,
            1,
            false,
            null,
            null,
            null,
            $specificPrice,
            true,
            true,
            $context
        );
    }

    /**
     * Ejecuta $callback con la tienda conectada como contexto y restaura el anterior.
     *
     * @param Context|null $otherContext Contexto propio del llamador, si no es el global
     *
     * @return mixed Lo que devuelva $callback
     */
    public static function run(callable $callback, $otherContext = null)
    {
        $idShop = YujuShopStock::getShopId();
        $contexts = [Context::getContext()];
        if ($otherContext !== null && $otherContext !== $contexts[0]) {
            $contexts[] = $otherContext;
        }

        $previousType = Shop::getContext();
        $previousId = null;
        if ($previousType === Shop::CONTEXT_SHOP) {
            $previousId = Shop::getContextShopID();
        } elseif ($previousType === Shop::CONTEXT_GROUP) {
            $previousId = Shop::getContextShopGroupID();
        }
        $previousShops = [];
        foreach ($contexts as $i => $context) {
            $previousShops[$i] = $context->shop;
        }

        try {
            Shop::setContext(Shop::CONTEXT_SHOP, $idShop);
            $shop = new Shop($idShop);
            foreach ($contexts as $context) {
                $context->shop = $shop;
            }

            return $callback();
        } finally {
            foreach ($contexts as $i => $context) {
                $context->shop = $previousShops[$i];
            }
            Shop::setContext($previousType, $previousId);
        }
    }
}
