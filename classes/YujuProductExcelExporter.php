<?php
/**
 * Genera un Excel con el formato "template-update-products.xlsx" de Yuju
 * a partir del catálogo de PrestaShop (una fila por producto o combinación).
 *
 * Se parte de la plantilla original para conservar listas desplegables,
 * hoja Options y Config; solo se rellenan las filas de datos de la hoja Products.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class YujuProductExcelExporter
{
    private const TEMPLATE = '/../resources/template-update-products.xlsx';
    private const SHEET = 'xl/worksheets/sheet1.xml';
    private const FIRST_DATA_ROW = 3;

    /** Columnas de la plantilla (letra => encabezado, solo las que rellenamos). */
    private const COL_SKU = 'A';
    private const COL_NAME = 'B';
    private const COL_DESC = 'C';
    private const COL_BRAND = 'D';
    private const COL_TAX = 'H';
    private const COL_STOCK = 'J';
    private const COL_PRICE = 'K';
    private const COL_AVAIL = 'P';
    private const COL_COND = 'S';
    private const COL_DIM_UNIT = 'V';
    private const COL_WIDTH = 'W';
    private const COL_HEIGHT = 'X';
    private const COL_DEPTH = 'Y';
    private const COL_WEIGHT_UNIT = 'AC';
    private const COL_PKG_WEIGHT = 'AE';
    private const COL_WEIGHT = 'AG';
    private const COL_MPN = 'AK';
    private const COL_COST = 'CW';
    private const COL_EAN = 'CY';
    private const COL_UPC = 'CZ';

    private const ALLOWED_TAX = ['0', '5', '8', '10', '10.5', '16', '19', '21'];

    /**
     * Construye el archivo y devuelve su ruta temporal.
     */
    public function build($idLang, $idShop, $onlyActive = true)
    {
        $template = __DIR__ . self::TEMPLATE;
        if (!is_file($template)) {
            throw new Exception('No se encontró la plantilla resources/template-update-products.xlsx');
        }
        if (!class_exists('ZipArchive')) {
            throw new Exception('La extensión PHP zip no está disponible');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'yuju_xlsx_');
        copy($template, $tmp);

        $zip = new ZipArchive();
        if ($zip->open($tmp) !== true) {
            throw new Exception('No se pudo abrir la plantilla Excel');
        }

        $xml = $zip->getFromName(self::SHEET);
        if ($xml === false) {
            $zip->close();
            throw new Exception('La plantilla no contiene la hoja Products esperada');
        }

        $rows = $this->collectRows((int) $idLang, (int) $idShop, $onlyActive);
        $xml = $this->injectRows($xml, $rows);

        $zip->addFromString(self::SHEET, $xml);
        $zip->close();

        return $tmp;
    }

    private function collectRows($idLang, $idShop, $onlyActive)
    {
        $sql = new DbQuery();
        $sql->select('p.id_product');
        $sql->from('product', 'p');
        $sql->innerJoin('product_shop', 'ps', 'ps.id_product = p.id_product AND ps.id_shop = ' . (int) $idShop);
        if ($onlyActive) {
            $sql->where('ps.active = 1');
        }
        $sql->orderBy('p.id_product ASC');
        $ids = Db::getInstance()->executeS($sql) ?: [];

        $rows = [];
        foreach ($ids as $r) {
            $product = new Product((int) $r['id_product'], false, $idLang, $idShop);
            if (!Validate::isLoadedObject($product)) {
                continue;
            }

            $brand = $product->id_manufacturer ? Manufacturer::getNameById((int) $product->id_manufacturer) : '';
            $combinations = $product->hasAttributes()
                ? $product->getAttributeCombinations($idLang)
                : [];

            if (empty($combinations)) {
                $rows[] = $this->buildRow($product, $brand, null, $idShop);
                continue;
            }

            // getAttributeCombinations devuelve una fila por atributo: agrupar por combinación.
            $byAttr = [];
            foreach ($combinations as $c) {
                $byAttr[(int) $c['id_product_attribute']] = $c;
            }
            foreach ($byAttr as $idAttr => $c) {
                $rows[] = $this->buildRow($product, $brand, $c, $idShop);
            }
        }

        return $rows;
    }

    private function buildRow(Product $product, $brand, $combination, $idShop)
    {
        $idAttr = $combination ? (int) $combination['id_product_attribute'] : 0;

        $sku = $combination && !empty($combination['reference'])
            ? $combination['reference']
            : $product->reference;
        $ean = $combination && !empty($combination['ean13']) ? $combination['ean13'] : $product->ean13;
        $upc = $combination && !empty($combination['upc']) ? $combination['upc'] : $product->upc;

        $price = (float) Product::getPriceStatic(
            (int) $product->id,
            true,
            $idAttr ?: null,
            2,
            null,
            false,
            true
        );
        $stock = max(0, (int) StockAvailable::getQuantityAvailableByProduct((int) $product->id, $idAttr, (int) $idShop));

        $weight = (float) $product->weight + ($combination ? (float) $combination['weight'] : 0);

        $taxRate = '';
        $rate = (float) Tax::getProductTaxRate((int) $product->id);
        $rateKey = rtrim(rtrim(number_format($rate, 1, '.', ''), '0'), '.');
        if (in_array($rateKey, self::ALLOWED_TAX, true)) {
            $taxRate = $rateKey . '%';
        }

        $name = $product->name;
        if ($combination) {
            $attrNames = [];
            foreach (Product::getAttributesParams((int) $product->id, $idAttr) as $a) {
                $attrNames[] = $a['name'];
            }
            if ($attrNames) {
                $name .= ' - ' . implode(' / ', $attrNames);
            }
        }

        $row = [
            self::COL_SKU => (string) $sku,
            self::COL_NAME => (string) $name,
            self::COL_DESC => trim(strip_tags((string) $product->description)) ?: trim(strip_tags((string) $product->description_short)),
            self::COL_BRAND => (string) $brand,
            self::COL_TAX => $taxRate,
            self::COL_STOCK => $stock,
            self::COL_PRICE => $price,
            self::COL_AVAIL => $stock > 0 ? 'En stock' : 'Fuera de stock',
            self::COL_COND => $product->condition === 'used' ? 'Usado' : 'Nuevo',
            self::COL_MPN => (string) $product->mpn,
            self::COL_COST => (float) $product->wholesale_price > 0 ? (float) $product->wholesale_price : '',
            self::COL_EAN => (string) $ean,
            self::COL_UPC => (string) $upc,
        ];

        if ((float) $product->width > 0 || (float) $product->height > 0 || (float) $product->depth > 0) {
            $row[self::COL_DIM_UNIT] = 'cm';
            $row[self::COL_WIDTH] = (float) $product->width;
            $row[self::COL_HEIGHT] = (float) $product->height;
            $row[self::COL_DEPTH] = (float) $product->depth;
        }
        if ($weight > 0) {
            $row[self::COL_WEIGHT_UNIT] = 'kg';
            $row[self::COL_WEIGHT] = $weight;
            $row[self::COL_PKG_WEIGHT] = $weight;
        }

        return $row;
    }

    private function injectRows($xml, array $rows)
    {
        $start = strpos($xml, '<row r="' . self::FIRST_DATA_ROW . '"');
        $end = strpos($xml, '</sheetData>');
        if ($start === false || $end === false) {
            throw new Exception('Estructura inesperada en la hoja Products');
        }

        $out = '';
        $r = self::FIRST_DATA_ROW;
        foreach ($rows as $row) {
            $cells = '';
            // Las celdas de una fila deben ir ordenadas por columna.
            uksort($row, function ($a, $b) {
                return $this->colIndex($a) <=> $this->colIndex($b);
            });
            foreach ($row as $col => $value) {
                if ($value === '' || $value === null) {
                    continue;
                }
                $ref = $col . $r;
                if (is_int($value) || is_float($value)) {
                    $cells .= '<c r="' . $ref . '"><v>' . $this->num($value) . '</v></c>';
                } else {
                    $cells .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">'
                        . $this->esc($value) . '</t></is></c>';
                }
            }
            $out .= '<row r="' . $r . '">' . $cells . '</row>';
            ++$r;
        }

        $xml = substr($xml, 0, $start) . $out . substr($xml, $end);
        $last = max(self::FIRST_DATA_ROW, $r - 1);

        return preg_replace('/<dimension ref="[^"]*"\/>/', '<dimension ref="A1:FH' . $last . '"/>', $xml, 1);
    }

    private function colIndex($letters)
    {
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n;
    }

    private function num($value)
    {
        return rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.') ?: '0';
    }

    private function esc($value)
    {
        // Quitar caracteres de control inválidos en XML 1.0 y escapar.
        $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', (string) $value);

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
