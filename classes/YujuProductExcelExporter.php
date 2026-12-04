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

require_once dirname(__FILE__) . '/YujuShopStock.php';

class YujuProductExcelExporter
{
    private const TEMPLATE = '/../resources/template-update-products.xlsx';
    private const SHEET = 'xl/worksheets/sheet1.xml';
    private const FIRST_DATA_ROW = 3;

    /** Resumen de la última exportación. */
    public $stats = ['products' => 0, 'without_sku' => 0, 'rows' => 0];

    /** Columnas de la plantilla (letra => encabezado, solo las que rellenamos). */
    private const COL_SKU = 'A';
    private const COL_STOCK = 'J';
    private const COL_PRICE = 'K';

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
        $this->stats['rows'] = count($rows);
        if (!$rows) {
            $zip->close();
            @unlink($tmp);

            return null;
        }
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
        $this->stats['products'] = count($ids);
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
                if ($built = $this->buildRow($product, $brand, null, $idShop)) {
                    $rows[] = $built;
                }
                continue;
            }

            // getAttributeCombinations devuelve una fila por atributo: agrupar por combinación.
            $byAttr = [];
            foreach ($combinations as $c) {
                $byAttr[(int) $c['id_product_attribute']] = $c;
            }
            foreach ($byAttr as $idAttr => $c) {
                if ($built = $this->buildRow($product, $brand, $c, $idShop)) {
                    $rows[] = $built;
                }
            }
        }

        return $rows;
    }

    private function buildRow(Product $product, $brand, $combination, $idShop)
    {
        $idAttr = $combination ? (int) $combination['id_product_attribute'] : 0;

        // El SKU identifica la oferta en Yuju. En variaciones se usa solo el de la
        // combinación (con el del producto se duplicarían SKUs entre variaciones).
        $sku = $combination ? ($combination['reference'] ?? '') : $product->reference;
        if (trim((string) $sku) === '') {
            ++$this->stats['without_sku'];

            return null;
        }

        $price = (float) Product::getPriceStatic(
            (int) $product->id,
            true,
            $idAttr ?: null,
            2,
            null,
            false,
            true
        );
        $stock = max(0, YujuShopStock::getQuantity($product->id, $idAttr));

        return [
            self::COL_SKU => (string) $sku,
            self::COL_STOCK => $stock,
            self::COL_PRICE => $price,
        ];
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
        $xml = preg_replace('/topLeftCell="[^"]*"/', 'topLeftCell="A1"', $xml, 1);
        $xml = preg_replace('/<selection [^>]*\/>/', '<selection pane="topLeft" activeCell="A3" activeCellId="0" sqref="A3"/>', $xml, 1);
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
