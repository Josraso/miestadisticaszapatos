<?php
/**
 * Consultas e informes de Mi Estadísticas Zapatos.
 *
 * Criterios comunes a todos los informes:
 * - Ventas: pedidos válidos, menos las unidades devueltas o reembolsadas, en la moneda por defecto.
 * - Las ventas y el stock se calculan por separado y se unen por combinación, para que
 *   los atributos de una combinación nunca multipliquen las cifras.
 * - Se respeta la tienda o el grupo elegido en la multitienda.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class MiestadisticaszapatosReports
{
    /** Días sobre los que se calcula el ritmo de venta en las ventas perdidas */
    const RATE_DAYS = 180;

    /** Qué productos cuentan en los informes de stock */
    public static $states = array('activos', 'desactivados', 'todos');

    protected $context;
    protected $idLang;
    protected $f = array();
    protected $memo = array();

    public function __construct($context)
    {
        $this->context = $context;
        $this->idLang = (int) $context->language->id;
    }

    /* ------------------------------------------------------------------ */
    /* Catálogo de informes y filtros                                      */
    /* ------------------------------------------------------------------ */

    public function getList()
    {
        return array(
            'resumen' => array('title' => 'Resumen', 'group' => 'Ventas'),
            'productos' => array('title' => 'Productos más vendidos', 'group' => 'Ventas'),
            'tallas' => array('title' => 'Ventas por talla', 'group' => 'Ventas'),
            'combinaciones' => array('title' => 'Combinaciones más vendidas', 'group' => 'Ventas'),
            'anterior' => array('title' => 'Comparar con el año anterior', 'group' => 'Ventas'),
            'margen' => array('title' => 'Margen', 'group' => 'Ventas'),
            'devoluciones' => array('title' => 'Devoluciones por talla', 'group' => 'Ventas'),
            'curva' => array('title' => 'Curva de tallas', 'group' => 'Tallas y compras'),
            'rotas' => array('title' => 'Curvas rotas', 'group' => 'Tallas y compras'),
            'agotadas' => array('title' => 'Tallas agotadas', 'group' => 'Tallas y compras'),
            'reposicion' => array('title' => 'Sugerencias de reposición', 'group' => 'Tallas y compras'),
            'proveedor' => array('title' => 'Pedido a proveedor', 'group' => 'Tallas y compras'),
            'perdidas' => array('title' => 'Ventas perdidas', 'group' => 'Tallas y compras'),
            'sinventas' => array('title' => 'Sin ventas', 'group' => 'Stock parado'),
            'rotacion' => array('title' => 'Baja rotación', 'group' => 'Stock parado'),
            'antiguedad' => array('title' => 'Antigüedad del stock', 'group' => 'Stock parado'),
            'temporada' => array('title' => 'Cierre de temporada', 'group' => 'Stock parado'),
        );
    }

    /** Filtros propios de cada informe, con su valor por defecto (los de catálogo van en todos) */
    protected function defaults($key)
    {
        $range = array('desde' => date('Y-m-d', strtotime('-29 days')), 'hasta' => date('Y-m-d'));
        $year = array('desde' => date('Y-01-01'), 'hasta' => date('Y-m-d'));
        $long = array('desde' => date('Y-m-d', strtotime('-179 days')), 'hasta' => date('Y-m-d'));
        $map = array(
            'resumen' => $range + array('iva' => 1),
            'productos' => $range + array('iva' => 1),
            'tallas' => $range + array('iva' => 1),
            // Sin atributo de color en Ajustes, se empieza viendo solo la talla
            'combinaciones' => $range + array('iva' => 1, 'ver' => (int) Configuration::getGlobalValue('MIESTADISTICASZAPATOS_COLOR') ? 'todo' : 'talla'),
            'anterior' => $year + array('iva' => 1),
            'margen' => $range + array('agrupar' => 'producto'),
            'devoluciones' => $long + array('min' => 2),
            'curva' => $long + array('atributo' => 'talla'),
            'rotas' => array('dias' => 180, 'pct' => 50),
            'agotadas' => array('dias' => 30, 'min' => 3),
            'reposicion' => array('dias' => 90, 'cubrir' => 30),
            'proveedor' => array('dias' => 90, 'cubrir' => 30),
            'perdidas' => $range + array('iva' => 1),
            'sinventas' => array('dias' => 180),
            'rotacion' => array('dias' => 90, 'min' => 3),
            'antiguedad' => array(),
            'temporada' => $long,
            'ficha' => $long + array('iva' => 1),
        );

        $filters = isset($map[$key]) ? $map[$key] : array();
        if (in_array($key, array('resumen', 'curva', 'sinventas', 'rotacion', 'antiguedad', 'temporada'), true)) {
            $default = (string) Configuration::getGlobalValue('MIESTADISTICASZAPATOS_ESTADO');
            $filters['estado'] = in_array($default, self::$states, true) ? $default : 'activos';
        }

        return $filters;
    }

    protected function readFilters($key)
    {
        $f = $this->defaults($key);
        foreach (array('desde', 'hasta') as $name) {
            if (isset($f[$name])) {
                $date = $this->parseDate(Tools::getValue('mez_' . $name));
                $f[$name] = $date !== '' ? $date : $f[$name];
            }
        }
        if (isset($f['desde']) && $f['desde'] > $f['hasta']) {
            $swap = $f['desde'];
            $f['desde'] = $f['hasta'];
            $f['hasta'] = $swap;
        }
        foreach (array('dias' => 3650, 'cubrir' => 365, 'min' => 100000, 'pct' => 100) as $name => $max) {
            if (isset($f[$name])) {
                $f[$name] = max(1, min($max, (int) Tools::getValue('mez_' . $name, $f[$name])));
            }
        }
        if (isset($f['iva'])) {
            $f['iva'] = (int) Tools::getValue('mez_iva', $f['iva']) ? 1 : 0;
        }
        if (isset($f['agrupar'])) {
            $f['agrupar'] = Tools::getValue('mez_agrupar') === 'marca' ? 'marca' : 'producto';
        }
        if (isset($f['ver'])) {
            $view = (string) Tools::getValue('mez_ver');
            $f['ver'] = in_array($view, array('todo', 'talla', 'color'), true) ? $view : $f['ver'];
        }
        if (isset($f['atributo'])) {
            $f['atributo'] = Tools::getValue('mez_atributo') === 'color' ? 'color' : 'talla';
        }
        if (isset($f['estado'])) {
            $state = (string) Tools::getValue('mez_estado');
            $f['estado'] = in_array($state, self::$states, true) ? $state : $f['estado'];
        }
        foreach (array('cat', 'marca', 'prov') as $name) {
            $f[$name] = $key === 'ficha' ? 0 : max(0, (int) Tools::getValue('mez_' . $name));
        }

        return $f;
    }

    protected function parseDate($value)
    {
        $value = trim((string) $value);
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        if (preg_match('#^(\d{4})-(\d{2})-(\d{2})$#', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $value;
        }

        return '';
    }

    /** Filtros de catálogo, que se conservan al cambiar de informe */
    public function getSharedParams()
    {
        $params = array();
        foreach (array('cat', 'marca', 'prov') as $name) {
            $value = max(0, (int) Tools::getValue('mez_' . $name));
            if ($value) {
                $params['mez_' . $name] = $value;
            }
        }
        if (in_array((string) Tools::getValue('mez_estado'), self::$states, true)) {
            $params['mez_estado'] = (string) Tools::getValue('mez_estado');
        }

        return $params;
    }

    /** Todos los filtros del informe, para la paginación y el CSV */
    public function getParams($key)
    {
        $params = array();
        foreach ($this->readFilters($key) as $name => $value) {
            $params['mez_' . $name] = $value;
        }
        if ($key === 'ficha') {
            $params['mez_ficha'] = (int) Tools::getValue('mez_ficha');
        }

        return $params;
    }

    /** Campos del formulario de filtros */
    public function getFields($key)
    {
        $f = $this->readFilters($key);
        $labels = array(
            'dias' => 'Días de ventas que se miran',
            'cubrir' => 'Días de venta que quieres cubrir',
            'min' => 'Unidades mínimas',
            'pct' => 'Tallas con stock, como mucho (%)',
        );
        if ($key === 'rotacion') {
            $labels['min'] = 'Menos de estas unidades vendidas';
        } elseif ($key === 'devoluciones') {
            $labels['min'] = 'Devueltas, como mínimo';
        } elseif ($key === 'agotadas') {
            $labels['min'] = 'Vendidas, como mínimo';
        } elseif ($key === 'sinventas') {
            $labels['dias'] = 'Días sin vender';
        }

        $fields = array();
        if (isset($f['desde'])) {
            $fields[] = array('name' => 'mez_desde', 'label' => 'Desde', 'type' => 'date', 'value' => $this->showDate($f['desde']));
            $fields[] = array('name' => 'mez_hasta', 'label' => 'Hasta', 'type' => 'date', 'value' => $this->showDate($f['hasta']));
        }
        foreach ($labels as $name => $label) {
            if (isset($f[$name])) {
                $fields[] = array('name' => 'mez_' . $name, 'label' => $label, 'type' => 'number', 'value' => $f[$name]);
            }
        }
        if (isset($f['iva'])) {
            $fields[] = $this->select('mez_iva', 'Importes', $f['iva'], array(1 => 'Con IVA', 0 => 'Sin IVA'));
        }
        if (isset($f['agrupar'])) {
            $fields[] = $this->select('mez_agrupar', 'Agrupar por', $f['agrupar'], array('producto' => 'Modelo', 'marca' => 'Marca'));
        }
        if (isset($f['ver'])) {
            $fields[] = $this->select('mez_ver', 'Ver por', $f['ver'], array('todo' => 'Talla y color', 'talla' => 'Solo talla', 'color' => 'Solo color'));
        }
        if (isset($f['atributo'])) {
            $fields[] = $this->select('mez_atributo', 'Ver por', $f['atributo'], array('talla' => 'Talla', 'color' => 'Color'));
        }
        if (isset($f['estado'])) {
            $fields[] = $this->select('mez_estado', 'Stock de productos', $f['estado'], self::stateNames());
        }
        if ($key !== 'ficha') {
            $fields[] = $this->select('mez_cat', 'Categoría', $f['cat'], array(0 => 'Todas') + $this->categories());
            $fields[] = $this->select('mez_marca', 'Marca', $f['marca'], array(0 => 'Todas') + $this->names('manufacturer'));
            $fields[] = $this->select('mez_prov', 'Proveedor', $f['prov'], array(0 => 'Todos') + $this->names('supplier'));
        }

        return $fields;
    }

    public static function stateNames()
    {
        return array('activos' => 'Solo activados', 'desactivados' => 'Solo desactivados', 'todos' => 'Todos');
    }

    protected function select($name, $label, $value, array $options)
    {
        $list = array();
        foreach ($options as $key => $text) {
            $list[] = array('value' => $key, 'text' => $text, 'selected' => (string) $key === (string) $value);
        }

        return array('name' => $name, 'label' => $label, 'type' => 'select', 'options' => $list);
    }

    /* ------------------------------------------------------------------ */
    /* Datos base                                                          */
    /* ------------------------------------------------------------------ */

    protected function query($sql)
    {
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($sql);

        return is_array($rows) ? $rows : array();
    }

    protected function t($table)
    {
        return '`' . _DB_PREFIX_ . $table . '`';
    }

    protected function showDate($date)
    {
        return date('d/m/Y', strtotime($date));
    }

    protected function daysAgo($days)
    {
        return date('Y-m-d', strtotime('-' . (int) $days . ' days'));
    }

    /** Primer día de un periodo de N días que termina hoy, hoy incluido */
    protected function periodStart($days)
    {
        return $this->daysAgo((int) $days - 1);
    }

    protected function days($from, $to)
    {
        return (int) round((strtotime($to . ' 12:00:00') - strtotime($from . ' 12:00:00')) / 86400);
    }

    protected function shops()
    {
        $ids = array_map('intval', Shop::getContextListShopID());

        return $ids ? implode(',', $ids) : '0';
    }

    /** Filas de stock que corresponden a las tiendas elegidas (con stock compartido o sin compartir) */
    protected function stockScopes()
    {
        if (!isset($this->memo['scopes'])) {
            $scopes = array();
            foreach ($this->query('SELECT s.`id_shop`, s.`id_shop_group`, g.`share_stock`
                FROM ' . $this->t('shop') . ' s
                INNER JOIN ' . $this->t('shop_group') . ' g ON g.`id_shop_group` = s.`id_shop_group`
                WHERE s.`id_shop` IN (' . $this->shops() . ')') as $row) {
                $scope = $row['share_stock'] ? array(0, (int) $row['id_shop_group']) : array((int) $row['id_shop'], 0);
                $scopes[implode('-', $scope)] = $scope;
            }
            $this->memo['scopes'] = array_values($scopes);
        }

        return $this->memo['scopes'];
    }

    protected function stockWhere($alias)
    {
        $or = array();
        foreach ($this->stockScopes() as $scope) {
            $or[] = '(' . $alias . '.`id_shop` = ' . $scope[0] . ' AND ' . $alias . '.`id_shop_group` = ' . $scope[1] . ')';
        }

        return $or ? '(' . implode(' OR ', $or) . ')' : '0';
    }

    /** Condición de los filtros de categoría, marca y proveedor sobre el producto */
    protected function productWhere()
    {
        $sql = '';
        if (!empty($this->f['ficha'])) {
            $sql .= ' AND p.`id_product` = ' . (int) $this->f['ficha'];
        }
        if (!empty($this->f['cat'])) {
            $sql .= ' AND p.`id_product` IN (SELECT cp.`id_product` FROM ' . $this->t('category_product') . ' cp
                INNER JOIN ' . $this->t('category') . ' c ON c.`id_category` = cp.`id_category`
                INNER JOIN ' . $this->t('category') . ' r ON r.`id_category` = ' . (int) $this->f['cat'] . '
                    AND c.`nleft` >= r.`nleft` AND c.`nright` <= r.`nright`)';
        }
        if (!empty($this->f['marca'])) {
            $sql .= ' AND p.`id_manufacturer` = ' . (int) $this->f['marca'];
        }
        if (!empty($this->f['prov'])) {
            $sql .= ' AND (p.`id_supplier` = ' . (int) $this->f['prov'] . ' OR p.`id_product` IN (
                SELECT psu.`id_product` FROM ' . $this->t('product_supplier') . ' psu WHERE psu.`id_supplier` = ' . (int) $this->f['prov'] . '))';
        }

        return $sql;
    }

    /** Unidades de la línea que no se han devuelto ni reembolsado */
    protected function netUnits()
    {
        return '(CAST(od.`product_quantity` AS SIGNED) - ' . $this->backUnits() . ')';
    }

    protected function backUnits()
    {
        return 'LEAST(CAST(od.`product_quantity` AS SIGNED), CAST(od.`product_quantity_refunded` AS SIGNED) + CAST(od.`product_quantity_return` AS SIGNED))';
    }

    /** Importe neto de la línea en la moneda por defecto */
    protected function netAmount($withTax)
    {
        return '(od.`' . ($withTax ? 'total_price_tax_incl' : 'total_price_tax_excl') . '` * ' . $this->netUnits()
            . ' / GREATEST(od.`product_quantity`, 1) / IF(o.`conversion_rate` > 0, o.`conversion_rate`, 1))';
    }

    protected function salesFrom($from, $to, $join = '', $valid = 'o.`valid` = 1')
    {
        $sql = ' FROM ' . $this->t('order_detail') . ' od
            INNER JOIN ' . $this->t('orders') . ' o ON o.`id_order` = od.`id_order`
            LEFT JOIN ' . $this->t('product') . ' p ON p.`id_product` = od.`product_id`
            ' . $join . '
            WHERE ' . $valid . ' AND o.`id_shop` IN (' . $this->shops() . ')' . $this->productWhere();
        if ($from) {
            $sql .= ' AND o.`date_add` >= \'' . pSQL($from) . ' 00:00:00\'';
        }
        if ($to) {
            $sql .= ' AND o.`date_add` <= \'' . pSQL($to) . ' 23:59:59\'';
        }

        return $sql;
    }

    protected function withTax()
    {
        return !isset($this->f['iva']) || $this->f['iva'];
    }

    /** Ventas netas por combinación en un periodo: 'producto-combinación' => fila */
    protected function sales($from, $to)
    {
        $memo = 'sales' . $from . $to;
        if (!isset($this->memo[$memo])) {
            $out = array();
            foreach ($this->query('SELECT od.`product_id` AS idp, od.`product_attribute_id` AS ipa,
                    MAX(od.`product_name`) AS nombre, MAX(p.`id_product`) AS existe, MAX(p.`id_manufacturer`) AS marca,
                    SUM(' . $this->netUnits() . ') AS uds, SUM(' . $this->netAmount($this->withTax()) . ') AS importe,
                    COUNT(DISTINCT IF(' . $this->netUnits() . ' > 0, o.`id_order`, NULL)) AS pedidos
                ' . $this->salesFrom($from, $to) . '
                GROUP BY od.`product_id`, od.`product_attribute_id`') as $row) {
                $out[$row['idp'] . '-' . $row['ipa']] = $row;
            }
            $this->memo[$memo] = $out;
        }

        return $this->memo[$memo];
    }

    /** Ventas netas agrupadas por una expresión del pedido (mes, día de la semana, forma de pago…) */
    protected function salesBy($expression, $from, $to)
    {
        $out = array();
        foreach ($this->query('SELECT ' . $expression . ' AS clave,
                COUNT(DISTINCT IF(' . $this->netUnits() . ' > 0, o.`id_order`, NULL)) AS pedidos,
                SUM(' . $this->netUnits() . ') AS uds, SUM(' . $this->netAmount($this->withTax()) . ') AS importe
            ' . $this->salesFrom($from, $to) . '
            GROUP BY clave ORDER BY clave') as $row) {
            $out[(string) $row['clave']] = $row;
        }

        return $out;
    }

    /** Fecha de la última venta de cada combinación, desde siempre */
    protected function lastSales()
    {
        if (!isset($this->memo['last'])) {
            $out = array();
            foreach ($this->query('SELECT od.`product_id` AS idp, od.`product_attribute_id` AS ipa, MAX(o.`date_add`) AS ultima
                ' . $this->salesFrom('', '') . ' AND ' . $this->netUnits() . ' > 0
                GROUP BY od.`product_id`, od.`product_attribute_id`') as $row) {
                $out[$row['idp'] . '-' . $row['ipa']] = $row['ultima'];
            }
            $this->memo['last'] = $out;
        }

        return $this->memo['last'];
    }

    /**
     * Stock y coste de cada combinación del catálogo (o del producto, si no tiene combinaciones).
     * El coste es el de la combinación y, si está a cero, el del producto.
     * Lleva todos los productos, activados o no.
     */
    protected function allStock()
    {
        if (!isset($this->memo['stock'])) {
            $out = array();
            foreach ($this->query('SELECT p.`id_product` AS idp, IFNULL(pa.`id_product_attribute`, 0) AS ipa,
                    IFNULL(k.`stock`, 0) AS stock, ps.`active` AS activo, ps.`alta`,
                    p.`id_supplier` AS prov, p.`id_manufacturer` AS marca,
                    COALESCE(NULLIF(pas.`coste`, 0), NULLIF(pa.`wholesale_price`, 0), NULLIF(ps.`coste`, 0), p.`wholesale_price`, 0) AS coste
                FROM ' . $this->t('product') . ' p
                INNER JOIN (
                    SELECT `id_product`, MAX(`active`) AS active, MAX(`wholesale_price`) AS coste, MIN(`date_add`) AS alta
                    FROM ' . $this->t('product_shop') . ' WHERE `id_shop` IN (' . $this->shops() . ') GROUP BY `id_product`
                ) ps ON ps.`id_product` = p.`id_product`
                LEFT JOIN ' . $this->t('product_attribute') . ' pa ON pa.`id_product` = p.`id_product`
                LEFT JOIN (
                    SELECT `id_product_attribute`, MAX(`wholesale_price`) AS coste
                    FROM ' . $this->t('product_attribute_shop') . ' WHERE `id_shop` IN (' . $this->shops() . ') GROUP BY `id_product_attribute`
                ) pas ON pas.`id_product_attribute` = pa.`id_product_attribute`
                LEFT JOIN (
                    SELECT sa.`id_product`, sa.`id_product_attribute`, SUM(sa.`quantity`) AS stock
                    FROM ' . $this->t('stock_available') . ' sa WHERE ' . $this->stockWhere('sa') . '
                    GROUP BY sa.`id_product`, sa.`id_product_attribute`
                ) k ON k.`id_product` = p.`id_product` AND k.`id_product_attribute` = IFNULL(pa.`id_product_attribute`, 0)
                WHERE p.`is_virtual` = 0 AND p.`cache_is_pack` = 0' . $this->productWhere()) as $row) {
                $row['stock'] = (int) $row['stock'];
                $row['valor'] = max(0, $row['stock']) * (float) $row['coste'];
                $row['estadotexto'] = $row['activo'] ? array('Activado', 'success') : array('Desactivado', 'default');
                $out[$row['idp'] . '-' . $row['ipa']] = $row;
            }
            $this->memo['stock'] = $out;
        }

        return $this->memo['stock'];
    }

    /** El stock anterior, solo con los productos activados o desactivados que pide el filtro */
    protected function stock()
    {
        $state = isset($this->f['estado']) ? $this->f['estado'] : 'todos';
        if ($state === 'todos') {
            return $this->allStock();
        }
        $active = $state === 'activos';

        return array_filter($this->allStock(), function ($row) use ($active) {
            return (bool) $row['activo'] === $active;
        });
    }

    /** Aviso del stock que queda en productos desactivados cuando el informe no lo cuenta */
    protected function inactiveNote()
    {
        if (!isset($this->f['estado']) || $this->f['estado'] !== 'activos') {
            return array();
        }
        $units = 0;
        $products = array();
        foreach ($this->allStock() as $row) {
            if (!$row['activo'] && $row['stock'] > 0) {
                $units += $row['stock'];
                $products[$row['idp']] = true;
            }
        }

        return $units ? array('No se cuentan ' . $units . ' unidades de stock que hay en ' . count($products) . ' productos desactivados. Para verlas, elige «Solo desactivados».') : array();
    }

    /** Talla o color de cada combinación: id_product_attribute => [id, nombre] */
    protected function attributes($which)
    {
        if (!isset($this->memo['attr' . $which])) {
            $group = (int) Configuration::getGlobalValue('MIESTADISTICASZAPATOS_' . Tools::strtoupper($which));
            $out = array();
            if ($group) {
                foreach ($this->query('SELECT pac.`id_product_attribute` AS ipa, a.`id_attribute` AS id, al.`name`
                    FROM ' . $this->t('attribute') . ' a
                    INNER JOIN ' . $this->t('product_attribute_combination') . ' pac ON pac.`id_attribute` = a.`id_attribute`
                    LEFT JOIN ' . $this->t('attribute_lang') . ' al ON al.`id_attribute` = a.`id_attribute` AND al.`id_lang` = ' . $this->idLang . '
                    WHERE a.`id_attribute_group` = ' . $group) as $row) {
                    $out[$row['ipa']] = array((int) $row['id'], (string) $row['name']);
                }
            }
            $this->memo['attr' . $which] = $out;
        }

        return $this->memo['attr' . $which];
    }

    protected function names($what)
    {
        if (!isset($this->memo['names' . $what])) {
            $out = array();
            foreach ($this->query('SELECT `id_' . $what . '` AS id, `name` FROM ' . $this->t($what) . ' ORDER BY `name`') as $row) {
                $out[(int) $row['id']] = $row['name'];
            }
            $this->memo['names' . $what] = $out;
        }

        return $this->memo['names' . $what];
    }

    protected function categories()
    {
        $out = array();
        foreach ($this->query('SELECT c.`id_category` AS id, c.`level_depth` AS nivel, MAX(cl.`name`) AS name
            FROM ' . $this->t('category') . ' c
            INNER JOIN ' . $this->t('category_shop') . ' cs ON cs.`id_category` = c.`id_category` AND cs.`id_shop` IN (' . $this->shops() . ')
            LEFT JOIN ' . $this->t('category_lang') . ' cl ON cl.`id_category` = c.`id_category` AND cl.`id_lang` = ' . $this->idLang . ' AND cl.`id_shop` = cs.`id_shop`
            WHERE c.`level_depth` > 1
            GROUP BY c.`id_category`, c.`level_depth`, c.`nleft` ORDER BY c.`nleft`') as $row) {
            $out[(int) $row['id']] = str_repeat('– ', max(0, (int) $row['nivel'] - 2)) . $row['name'];
        }

        return $out;
    }

    /**
     * Completa las filas que se van a enseñar con nombre, referencia y combinación.
     */
    public function decorate(array $rows)
    {
        $products = array();
        $combinations = array();
        foreach ($rows as $row) {
            if (!empty($row['idp'])) {
                $products[(int) $row['idp']] = true;
            }
            if (!empty($row['ipa'])) {
                $combinations[(int) $row['ipa']] = true;
            }
        }
        $names = array();
        if ($products) {
            foreach ($this->query('SELECT p.`id_product` AS id, p.`reference`, MAX(pl.`name`) AS name
                FROM ' . $this->t('product') . ' p
                LEFT JOIN ' . $this->t('product_lang') . ' pl ON pl.`id_product` = p.`id_product` AND pl.`id_lang` = ' . $this->idLang . ' AND pl.`id_shop` IN (' . $this->shops() . ')
                WHERE p.`id_product` IN (' . implode(',', array_keys($products)) . ') GROUP BY p.`id_product`, p.`reference`') as $row) {
                $names[$row['id']] = $row;
            }
        }
        $texts = array();
        $references = array();
        if ($combinations) {
            $in = implode(',', array_keys($combinations));
            foreach ($this->query('SELECT pac.`id_product_attribute` AS ipa, al.`name`
                FROM ' . $this->t('product_attribute_combination') . ' pac
                INNER JOIN ' . $this->t('attribute') . ' a ON a.`id_attribute` = pac.`id_attribute`
                INNER JOIN ' . $this->t('attribute_group') . ' ag ON ag.`id_attribute_group` = a.`id_attribute_group`
                LEFT JOIN ' . $this->t('attribute_lang') . ' al ON al.`id_attribute` = a.`id_attribute` AND al.`id_lang` = ' . $this->idLang . '
                WHERE pac.`id_product_attribute` IN (' . $in . ')
                ORDER BY ag.`position`, ag.`id_attribute_group`') as $row) {
                $texts[$row['ipa']][] = $row['name'];
            }
            foreach ($this->query('SELECT `id_product_attribute` AS ipa, `reference` FROM ' . $this->t('product_attribute') . '
                WHERE `id_product_attribute` IN (' . $in . ')') as $row) {
                $references[$row['ipa']] = $row['reference'];
            }
        }
        foreach ($rows as &$row) {
            if (empty($row['idp'])) {
                continue;
            }
            $known = isset($names[$row['idp']]) ? $names[$row['idp']] : null;
            $row['existe'] = $known !== null;
            $row['producto'] = $known !== null && $known['name'] !== null ? $known['name'] : (isset($row['nombre']) ? $row['nombre'] : 'Producto ' . (int) $row['idp']);
            $row['referencia'] = $known !== null ? $known['reference'] : '';
            if (!empty($row['ipa'])) {
                $row['combinacion'] = isset($texts[$row['ipa']]) ? implode(' - ', $texts[$row['ipa']]) : '';
                if (!empty($references[$row['ipa']])) {
                    $row['referencia'] = $references[$row['ipa']];
                }
            }
        }
        unset($row);

        return $rows;
    }

    /* ------------------------------------------------------------------ */
    /* Utilidades de cálculo                                               */
    /* ------------------------------------------------------------------ */

    protected function sortBy(array &$rows, $key, $second = '')
    {
        usort($rows, function ($a, $b) use ($key, $second) {
            if ($a[$key] != $b[$key]) {
                return $a[$key] < $b[$key] ? 1 : -1;
            }
            if ($second !== '' && $a[$second] != $b[$second]) {
                return $a[$second] < $b[$second] ? 1 : -1;
            }

            return 0;
        });
    }

    protected function percent($part, $total)
    {
        return $total > 0 ? $part * 100 / $total : 0;
    }

    /** Variación en %, o null si no hay con qué comparar */
    protected function change($now, $before)
    {
        return $before > 0 ? ($now - $before) * 100 / $before : null;
    }

    protected function units(array $sales, $key)
    {
        return isset($sales[$key]) ? (int) $sales[$key]['uds'] : 0;
    }

    protected function result($intro, array $tables, array $tiles = array(), array $notes = array())
    {
        return array('title' => '', 'intro' => $intro, 'tables' => $tables, 'tiles' => $tiles, 'notes' => $notes, 'matrix' => array());
    }

    protected function table($title, array $columns, array $rows, $main = true)
    {
        return array('title' => $title, 'columns' => $columns, 'rows' => $rows, 'main' => $main);
    }

    protected function costNote(array $rows)
    {
        $missing = 0;
        foreach ($rows as $row) {
            if ((float) $row['coste'] <= 0) {
                ++$missing;
            }
        }

        return $missing ? array('Hay ' . $missing . ' filas sin precio de coste en la ficha: su valor sale a cero.') : array();
    }

    public function run($key)
    {
        $this->memo = array();
        $this->f = $this->readFilters($key);
        $method = 'report' . Tools::ucfirst($key);

        return $this->$method();
    }

    /* ------------------------------------------------------------------ */
    /* Ventas                                                              */
    /* ------------------------------------------------------------------ */

    protected function reportResumen()
    {
        $from = $this->f['desde'];
        $to = $this->f['hasta'];
        $now = $this->salesBy('0', $from, $to);
        $now = $now ? reset($now) : array('pedidos' => 0, 'uds' => 0, 'importe' => 0);
        $old = $this->salesBy('0', $this->yearBefore($from), $this->yearBefore($to));
        $old = $old ? reset($old) : array('pedidos' => 0, 'uds' => 0, 'importe' => 0);
        $change = $this->change($now['importe'], $old['importe']);

        $stockUnits = 0;
        $stockValue = 0;
        $dead = 0;
        $deadCount = 0;
        $sinVentas = $this->idleRows(180);
        foreach ($this->stock() as $row) {
            $stockUnits += max(0, $row['stock']);
            $stockValue += $row['valor'];
        }
        foreach ($sinVentas as $row) {
            $dead += $row['valor'];
            ++$deadCount;
        }

        $tiles = array(
            array('Ventas de producto', $now['importe'], 'money', $change === null ? 'Sin ventas el año anterior' : sprintf('%s%s %% sobre el año anterior', $change > 0 ? '+' : '', number_format($change, 1, ',', '.'))),
            array('Pedidos', $now['pedidos'], 'int', 'Sin contar los devueltos enteros'),
            array('Unidades', $now['uds'], 'int', 'Devoluciones restadas'),
            array('Media por pedido', $now['pedidos'] ? $now['importe'] / $now['pedidos'] : 0, 'money', 'Sin gastos de envío'),
            array('Stock a precio de coste', $stockValue, 'money', number_format($stockUnits, 0, ',', '.') . ' unidades'),
            array('Stock sin vender en 180 días', $dead, 'money', $deadCount . ' combinaciones'),
            array('Tallas agotadas con demanda', count($this->soldOutRows(30, 3)), 'int', '3 o más vendidas en 30 días'),
            array('Combinaciones por reponer', count($this->restockRows(90, 30)), 'int', 'Para cubrir 30 días'),
        );

        $weekdays = array(1 => 'Domingo', 2 => 'Lunes', 3 => 'Martes', 4 => 'Miércoles', 5 => 'Jueves', 6 => 'Viernes', 7 => 'Sábado');
        $byDay = $this->salesBy('DAYOFWEEK(o.`date_add`)', $from, $to);
        $dayRows = array();
        foreach (array(2, 3, 4, 5, 6, 7, 1) as $day) {
            $row = isset($byDay[$day]) ? $byDay[$day] : array('pedidos' => 0, 'uds' => 0, 'importe' => 0);
            $row['dia'] = $weekdays[$day];
            $dayRows[] = $row;
        }
        $payments = array();
        foreach ($this->salesBy('o.`payment`', $from, $to) as $name => $row) {
            $row['pago'] = $name;
            $row['media'] = $row['pedidos'] ? $row['importe'] / $row['pedidos'] : 0;
            $payments[] = $row;
        }
        $this->sortBy($payments, 'importe');

        $common = array('pedidos' => array('Pedidos', 'int'), 'uds' => array('Unidades', 'int'), 'importe' => array('Importe', 'money'));

        return $this->result('Las cifras principales del periodo y las alertas de stock de hoy.', array(
            $this->table('Los 10 productos más vendidos', $this->productColumns(), array_slice($this->productRows(), 0, 10)),
            $this->table('Por día de la semana', array('dia' => array('Día', 'text')) + $common, $dayRows, false),
            $this->table('Por forma de pago', array('pago' => array('Forma de pago', 'text')) + $common + array('media' => array('Media por pedido', 'money')), $payments, false),
        ), $tiles, $this->inactiveNote());
    }

    protected function yearBefore($date)
    {
        $year = (int) substr($date, 0, 4) - 1;
        $month = (int) substr($date, 5, 2);
        $day = (int) substr($date, 8, 2);
        if (!checkdate($month, $day, $year)) {
            $day = 28;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    protected function productColumns()
    {
        return array(
            'producto' => array('Producto', 'text'),
            'referencia' => array('Referencia', 'text'),
            'uds' => array('Unidades', 'int'),
            'importe' => array('Importe', 'money'),
        );
    }

    protected function productRows()
    {
        $rows = array();
        foreach ($this->sales($this->f['desde'], $this->f['hasta']) as $row) {
            $id = $row['idp'];
            if (!isset($rows[$id])) {
                $rows[$id] = array('idp' => $id, 'nombre' => $row['nombre'], 'uds' => 0, 'importe' => 0);
            }
            $rows[$id]['uds'] += (int) $row['uds'];
            $rows[$id]['importe'] += (float) $row['importe'];
        }
        $rows = array_filter($rows, function ($row) {
            return $row['uds'] > 0;
        });
        $this->sortBy($rows, 'uds', 'importe');

        return $rows;
    }

    protected function reportProductos()
    {
        return $this->result('Unidades e importe de cada producto en el periodo, con las devoluciones restadas.', array(
            $this->table('', $this->productColumns(), $this->productRows()),
        ));
    }

    /** Ventas de toda la tienda (o de lo filtrado) sumadas por talla, sin mirar modelo ni color */
    protected function reportTallas()
    {
        $sizes = $this->attributes('talla');
        $rows = array();
        $models = array();
        $units = 0;
        $amount = 0;
        foreach ($this->sales($this->f['desde'], $this->f['hasta']) as $row) {
            if ($row['uds'] <= 0) {
                continue;
            }
            $name = isset($sizes[$row['ipa']]) ? $sizes[$row['ipa']][1] : 'Sin talla';
            if (!isset($rows[$name])) {
                $rows[$name] = array('talla' => $name, 'uds' => 0, 'importe' => 0);
            }
            $rows[$name]['uds'] += (int) $row['uds'];
            $rows[$name]['importe'] += (float) $row['importe'];
            $models[$name][$row['idp']] = true;
            $units += (int) $row['uds'];
            $amount += (float) $row['importe'];
        }
        foreach ($rows as $name => &$row) {
            $row['pct'] = $this->percent($row['uds'], $units);
            $row['modelos'] = count($models[$name]);
        }
        unset($row);
        $this->sortBy($rows, 'uds', 'importe');

        return $this->result(
            'Cuánto se vende de cada talla, sumando todos los modelos y colores. Filtra por categoría o marca para ver solo una parte.',
            array($this->table('', array(
                'talla' => array('Talla', 'text'),
                'uds' => array('Unidades', 'int'),
                'pct' => array('% de las unidades', 'pct'),
                'importe' => array('Importe', 'money'),
                'modelos' => array('Modelos distintos', 'int'),
            ), $rows)),
            array(array('Unidades', $units, 'int'), array('Importe', $amount, 'money'))
        );
    }

    protected function reportCombinaciones()
    {
        $view = $this->f['ver'];
        $stock = $this->allStock();
        $columns = array(
            'producto' => array('Producto', 'text'),
            'combinacion' => array('Combinación', 'text'),
            'referencia' => array('Referencia', 'text'),
            'uds' => array('Unidades', 'int'),
            'pedidos' => array('Pedidos', 'int'),
            'importe' => array('Importe', 'money'),
            'stock' => array('Stock', 'int'),
        );
        $rows = array();
        if ($view === 'todo') {
            foreach ($this->sales($this->f['desde'], $this->f['hasta']) as $key => $row) {
                if ($row['ipa'] && $row['uds'] > 0) {
                    $row['stock'] = isset($stock[$key]) ? $stock[$key]['stock'] : null;
                    $rows[] = $row;
                }
            }
            $this->sortBy($rows, 'uds', 'importe');

            return $this->result('Cada modelo por talla y color, con el stock que queda hoy.', array($this->table('', $columns, $rows)));
        }

        // Una fila por modelo y talla (o modelo y color), con lo demás sumado
        $map = $this->attributes($view);
        $title = $view === 'talla' ? 'Talla' : 'Color';
        foreach ($this->sales($this->f['desde'], $this->f['hasta']) as $row) {
            if (!$row['ipa'] || $row['uds'] <= 0) {
                continue;
            }
            $name = isset($map[$row['ipa']]) ? $map[$row['ipa']][1] : 'Sin ' . Tools::strtolower($title);
            $id = $row['idp'] . '|' . $name;
            if (!isset($rows[$id])) {
                $rows[$id] = array('idp' => $row['idp'], 'nombre' => $row['nombre'], 'valoratributo' => $name, 'uds' => 0, 'importe' => 0, 'stock' => null);
            }
            $rows[$id]['uds'] += (int) $row['uds'];
            $rows[$id]['importe'] += (float) $row['importe'];
        }
        foreach ($stock as $row) {
            $name = isset($map[$row['ipa']]) ? $map[$row['ipa']][1] : 'Sin ' . Tools::strtolower($title);
            $id = $row['idp'] . '|' . $name;
            if ($row['ipa'] && isset($rows[$id])) {
                $rows[$id]['stock'] += $row['stock'];
            }
        }
        $this->sortBy($rows, 'uds', 'importe');
        // Los pedidos no se pueden sumar: uno con dos colores contaría dos veces
        unset($columns['pedidos'], $columns['combinacion']);
        $columns = array('producto' => $columns['producto'], 'valoratributo' => array($title, 'text')) + $columns;

        return $this->result(
            $view === 'talla' ? 'Cada modelo por talla, con todos sus colores sumados.' : 'Cada modelo por color, con todas sus tallas sumadas.',
            array($this->table('', $columns, $rows))
        );
    }

    protected function reportAnterior()
    {
        $from = $this->f['desde'];
        $to = $this->f['hasta'];
        $oldFrom = $this->yearBefore($from);
        $oldTo = $this->yearBefore($to);
        $now = $this->salesBy('DATE_FORMAT(o.`date_add`, \'%Y-%m\')', $from, $to);
        $old = $this->salesBy('DATE_FORMAT(o.`date_add`, \'%Y-%m\')', $oldFrom, $oldTo);
        $empty = array('uds' => 0, 'importe' => 0, 'pedidos' => 0);

        $rows = array();
        $sum = array('uds' => 0, 'antes' => 0, 'importe' => 0, 'iantes' => 0);
        for ($month = substr($from, 0, 7); $month <= substr($to, 0, 7); $month = date('Y-m', strtotime($month . '-01 +1 month'))) {
            $before = sprintf('%04d', (int) substr($month, 0, 4) - 1) . substr($month, 4);
            $a = isset($now[$month]) ? $now[$month] : $empty;
            $b = isset($old[$before]) ? $old[$before] : $empty;
            $rows[] = $this->compareRow(array('mes' => substr($month, 5, 2) . '/' . substr($month, 0, 4)), $a, $b);
            $sum['uds'] += $a['uds'];
            $sum['antes'] += $b['uds'];
            $sum['importe'] += $a['importe'];
            $sum['iantes'] += $b['importe'];
        }

        $sizes = $this->attributes('talla');
        $bySize = array();
        foreach (array(0 => $this->sales($from, $to), 1 => $this->sales($oldFrom, $oldTo)) as $side => $sales) {
            foreach ($sales as $row) {
                $name = isset($sizes[$row['ipa']]) ? $sizes[$row['ipa']][1] : 'Sin talla';
                if (!isset($bySize[$name])) {
                    $bySize[$name] = array($empty, $empty);
                }
                $bySize[$name][$side]['uds'] += $row['uds'];
                $bySize[$name][$side]['importe'] += $row['importe'];
            }
        }
        uksort($bySize, 'strnatcasecmp');
        $sizeRows = array();
        foreach ($bySize as $name => $pair) {
            $sizeRows[] = $this->compareRow(array('talla' => (string) $name), $pair[0], $pair[1]);
        }

        $columns = array(
            'uds' => array('Unidades', 'int'),
            'antes' => array('Año anterior', 'int'),
            'vuds' => array('Variación %', 'points'),
            'importe' => array('Importe', 'money'),
            'iantes' => array('Año anterior', 'money'),
            'vimporte' => array('Variación %', 'points'),
        );

        return $this->result(
            'Compara el periodo elegido con las mismas fechas del año anterior: del ' . $this->showDate($oldFrom) . ' al ' . $this->showDate($oldTo) . '.',
            array(
                $this->table('Por mes', array('mes' => array('Mes', 'text')) + $columns, $rows),
                $this->table('Por talla', array('talla' => array('Talla', 'text')) + $columns, $sizeRows, false),
            ),
            array(
                array('Importe del periodo', $sum['importe'], 'money'),
                array('Importe del año anterior', $sum['iantes'], 'money'),
                array('Unidades del periodo', $sum['uds'], 'int'),
                array('Unidades del año anterior', $sum['antes'], 'int'),
            )
        );
    }

    protected function compareRow(array $row, array $a, array $b)
    {
        return $row + array(
            'uds' => $a['uds'],
            'antes' => $b['uds'],
            'vuds' => $this->change($a['uds'], $b['uds']),
            'importe' => $a['importe'],
            'iantes' => $b['importe'],
            'vimporte' => $this->change($a['importe'], $b['importe']),
        );
    }

    protected function reportMargen()
    {
        $byBrand = $this->f['agrupar'] === 'marca';
        $cost = 'COALESCE(NULLIF(od.`original_wholesale_price`, 0), NULLIF(pa.`wholesale_price`, 0), NULLIF(p.`wholesale_price`, 0), 0)';
        $sql = 'SELECT od.`product_id` AS idp, MAX(od.`product_name`) AS nombre, MAX(p.`id_manufacturer`) AS marca,
                SUM(' . $this->netUnits() . ') AS uds,
                SUM(' . $this->netAmount(false) . ') AS importe,
                SUM(' . $this->netUnits() . ' * ' . $cost . ') AS costes,
                SUM(IF(' . $cost . ' > 0, 0, ' . $this->netUnits() . ')) AS sin
            ' . $this->salesFrom($this->f['desde'], $this->f['hasta'], 'LEFT JOIN ' . $this->t('product_attribute') . ' pa ON pa.`id_product_attribute` = od.`product_attribute_id`') . '
            GROUP BY od.`product_id`';
        $brands = $this->names('manufacturer');
        $rows = array();
        $sum = array('importe' => 0, 'costes' => 0, 'sin' => 0);
        foreach ($this->query($sql) as $row) {
            if ($row['uds'] <= 0) {
                continue;
            }
            $sum['sin'] += $row['sin'];
            if ($row['sin'] > 0) {
                // Sin coste no hay margen que calcular: contarlo daría un 100 % falso
                continue;
            }
            $id = $byBrand ? 'm' . (int) $row['marca'] : 'p' . $row['idp'];
            if (!isset($rows[$id])) {
                $rows[$id] = $byBrand
                    ? array('nombremarca' => isset($brands[$row['marca']]) ? $brands[$row['marca']] : 'Sin marca')
                    : array('idp' => $row['idp'], 'nombre' => $row['nombre']);
                $rows[$id] += array('uds' => 0, 'importe' => 0, 'costes' => 0);
            }
            foreach (array('uds', 'importe', 'costes') as $key) {
                $rows[$id][$key] += $row[$key];
            }
            $sum['importe'] += $row['importe'];
            $sum['costes'] += $row['costes'];
        }
        foreach ($rows as &$row) {
            $row['margen'] = $row['importe'] - $row['costes'];
            $row['pct'] = $this->percent($row['margen'], $row['importe']);
        }
        unset($row);
        $this->sortBy($rows, 'margen');

        $notes = array('Importes sin IVA. No se descuentan los cupones del pedido ni los gastos de envío o de pago.');
        if ($sum['sin'] > 0) {
            $notes[] = 'Quedan fuera los productos con ventas sin precio de coste (' . (int) $sum['sin'] . ' unidades). Ponles el precio de coste para verlos aquí.';
        }

        return $this->result(
            'Lo que se gana por ' . ($byBrand ? 'marca' : 'modelo') . ', con el coste que tenía el producto cuando se vendió.',
            array($this->table('', ($byBrand
                ? array('nombremarca' => array('Marca', 'text'))
                : array('producto' => array('Producto', 'text'), 'referencia' => array('Referencia', 'text')))
                + array(
                    'uds' => array('Unidades', 'int'),
                    'importe' => array('Ventas sin IVA', 'money'),
                    'costes' => array('Coste', 'money'),
                    'margen' => array('Margen', 'money'),
                    'pct' => array('Margen %', 'pct'),
                ), $rows)),
            array(
                array('Ventas sin IVA', $sum['importe'], 'money'),
                array('Coste', $sum['costes'], 'money'),
                array('Margen', $sum['importe'] - $sum['costes'], 'money'),
                array('Margen %', $this->percent($sum['importe'] - $sum['costes'], $sum['importe']), 'pct'),
            ),
            $notes
        );
    }

    /**
     * Vendidas y devueltas por combinación. Cuentan los reembolsos y devoluciones del pedido, los pedidos
     * reembolsados enteros y las devoluciones pedidas por el cliente que no se hayan denegado.
     */
    protected function returns()
    {
        $refunded = (int) Configuration::get('PS_OS_REFUND');
        $sold = 'CAST(od.`product_quantity` AS SIGNED)';
        $join = 'LEFT JOIN (
                SELECT rd.`id_order_detail`, CAST(SUM(rd.`product_quantity`) AS SIGNED) AS uds
                FROM ' . $this->t('order_return_detail') . ' rd
                INNER JOIN ' . $this->t('order_return') . ' r ON r.`id_order_return` = rd.`id_order_return` AND r.`state` <> 4
                GROUP BY rd.`id_order_detail`
            ) d ON d.`id_order_detail` = od.`id_order_detail`';
        $valid = '(o.`valid` = 1 OR o.`current_state` = ' . $refunded . ')';

        return $this->query('SELECT od.`product_id` AS idp, od.`product_attribute_id` AS ipa, MAX(od.`product_name`) AS nombre,
                SUM(' . $sold . ') AS vendidas,
                SUM(IF(o.`current_state` = ' . $refunded . ', ' . $sold . ',
                    GREATEST(' . $this->backUnits() . ', LEAST(' . $sold . ', IFNULL(d.`uds`, 0))))) AS devueltas
            ' . $this->salesFrom($this->f['desde'], $this->f['hasta'], $join, $valid) . '
            GROUP BY od.`product_id`, od.`product_attribute_id`');
    }

    protected function reportDevoluciones()
    {
        $sizes = $this->attributes('talla');
        $rows = array();
        $models = array();
        $sold = 0;
        $back = 0;
        foreach ($this->returns() as $row) {
            $size = isset($sizes[$row['ipa']]) ? $sizes[$row['ipa']][1] : '';
            $id = $row['idp'] . '|' . $size;
            if (!isset($rows[$id])) {
                $rows[$id] = array('idp' => $row['idp'], 'nombre' => $row['nombre'], 'talla' => $size, 'vendidas' => 0, 'devueltas' => 0);
            }
            if (!isset($models[$row['idp']])) {
                $models[$row['idp']] = array(0, 0);
            }
            $rows[$id]['vendidas'] += $row['vendidas'];
            $rows[$id]['devueltas'] += $row['devueltas'];
            $models[$row['idp']][0] += $row['vendidas'];
            $models[$row['idp']][1] += $row['devueltas'];
            $sold += $row['vendidas'];
            $back += $row['devueltas'];
        }
        $average = $this->percent($back, $sold);
        $out = array();
        foreach ($rows as $row) {
            if ($row['devueltas'] < $this->f['min']) {
                continue;
            }
            $row['pct'] = $this->percent($row['devueltas'], $row['vendidas']);
            $row['modelo'] = $this->percent($models[$row['idp']][1], $models[$row['idp']][0]);
            if ($row['modelo'] >= 2 * $average) {
                $row['lectura'] = array('Falla el modelo entero', 'danger');
            } elseif ($row['pct'] >= 1.5 * $row['modelo']) {
                $row['lectura'] = array('Falla esta talla', 'warning');
            } else {
                $row['lectura'] = array('Dentro de lo normal', 'default');
            }
            $out[] = $row;
        }
        $this->sortBy($out, 'devueltas', 'pct');

        return $this->result(
            'Modelos y tallas que más vuelven. Si un modelo se devuelve mucho en todas las tallas, puede que talle grande o pequeño: conviene avisarlo en la ficha.',
            array($this->table('', array(
                'producto' => array('Producto', 'text'),
                'referencia' => array('Referencia', 'text'),
                'talla' => array('Talla', 'text'),
                'vendidas' => array('Vendidas', 'int'),
                'devueltas' => array('Devueltas', 'int'),
                'pct' => array('% de esta talla', 'pct'),
                'modelo' => array('% del modelo', 'pct'),
                'lectura' => array('Lectura', 'state'),
            ), $out)),
            array(
                array('Vendidas', $sold, 'int', 'Antes de restar devoluciones'),
                array('Devueltas', $back, 'int'),
                array('Media de la tienda', $average, 'pct'),
            ),
            array('Solo cuentan las devoluciones y los reembolsos registrados en PrestaShop. Las fechas son las del pedido.')
        );
    }

    /* ------------------------------------------------------------------ */
    /* Tallas y compras                                                    */
    /* ------------------------------------------------------------------ */

    protected function reportCurva()
    {
        $which = $this->f['atributo'];
        $title = $which === 'color' ? 'Color' : 'Talla';
        $map = $this->attributes($which);
        $sales = $this->sales($this->f['desde'], $this->f['hasta']);
        $rows = array();
        $soldTotal = 0;
        $stockTotal = 0;
        foreach (array(0 => $sales, 1 => $this->stock()) as $side => $source) {
            foreach ($source as $row) {
                if (!isset($map[$row['ipa']])) {
                    continue;
                }
                $name = $map[$row['ipa']][1];
                if (!isset($rows[$name])) {
                    $rows[$name] = array('nombreattr' => $name, 'uds' => 0, 'stock' => 0, 'valor' => 0);
                }
                if ($side === 0) {
                    $rows[$name]['uds'] += (int) $row['uds'];
                    $soldTotal += (int) $row['uds'];
                } else {
                    $rows[$name]['stock'] += max(0, $row['stock']);
                    $rows[$name]['valor'] += $row['valor'];
                    $stockTotal += max(0, $row['stock']);
                }
            }
        }
        uksort($rows, 'strnatcasecmp');
        foreach ($rows as &$row) {
            $row['pventas'] = $this->percent($row['uds'], $soldTotal);
            $row['pstock'] = $this->percent($row['stock'], $stockTotal);
            $row['diferencia'] = $row['pventas'] - $row['pstock'];
            if ($soldTotal === 0) {
                $row['lectura'] = array('Sin ventas para comparar', 'default');
            } elseif ($row['diferencia'] >= 2) {
                $row['lectura'] = array('Compra más', 'danger');
            } elseif ($row['diferencia'] <= -2) {
                $row['lectura'] = array('Compra menos', 'warning');
            } else {
                $row['lectura'] = array('Equilibrada', 'success');
            }
        }
        unset($row);
        $rows = array_values(array_filter($rows, function ($row) {
            return $row['uds'] > 0 || $row['stock'] > 0;
        }));

        return $this->result(
            'Compara qué parte de las ventas y qué parte del stock se lleva cada ' . Tools::strtolower($title) . '. Elige una categoría o una marca para afinar: la curva de niño no es la de hombre.',
            array($this->table('', array(
                'nombreattr' => array($title, 'text'),
                'uds' => array('Vendidas', 'int'),
                'pventas' => array('% de las ventas', 'pct'),
                'stock' => array('Stock', 'int'),
                'pstock' => array('% del stock', 'pct'),
                'diferencia' => array('Diferencia (puntos)', 'points'),
                'valor' => array('Valor a coste', 'money'),
                'lectura' => array('Lectura', 'state'),
            ), $rows)),
            array(array('Unidades vendidas', $soldTotal, 'int'), array('Unidades en stock', $stockTotal, 'int')),
            array_merge(array('La lectura avisa a partir de 2 puntos de diferencia. Las ventas incluyen los modelos que ya has desactivado.'), $this->inactiveNote())
        );
    }

    protected function reportRotas()
    {
        $sizes = $this->attributes('talla');
        $colors = $this->attributes('color');
        $sales = $this->sales($this->periodStart($this->f['dias']), date('Y-m-d'));
        $groups = array();
        foreach ($this->allStock() as $key => $row) {
            if (!$row['activo'] || !isset($sizes[$row['ipa']])) {
                continue;
            }
            $color = isset($colors[$row['ipa']]) ? $colors[$row['ipa']] : array(0, '');
            $id = $row['idp'] . '|' . $color[0];
            $size = $sizes[$row['ipa']][1];
            if (!isset($groups[$id])) {
                $groups[$id] = array('idp' => $row['idp'], 'color' => $color[1], 'tallas' => array(), 'valor' => 0, 'quedan' => 0);
            }
            if (!isset($groups[$id]['tallas'][$size])) {
                $groups[$id]['tallas'][$size] = array(0, 0);
            }
            $groups[$id]['tallas'][$size][0] += max(0, $row['stock']);
            $groups[$id]['tallas'][$size][1] += $this->units($sales, $key);
            $groups[$id]['valor'] += $row['valor'];
            $groups[$id]['quedan'] += max(0, $row['stock']);
        }
        $rows = array();
        foreach ($groups as $row) {
            $total = count($row['tallas']);
            uksort($row['tallas'], 'strnatcasecmp');
            $left = array();
            $missing = array();
            $demand = 0;
            foreach ($row['tallas'] as $size => $data) {
                if ($data[0] > 0) {
                    $left[] = $size . ' (' . $data[0] . ')';
                } else {
                    $missing[] = $size . ($data[1] > 0 ? ' (' . $data[1] . ' vendidas)' : '');
                    $demand += $data[1];
                }
            }
            if ($total < 3 || !$left || !$missing || $this->percent(count($left), $total) > $this->f['pct']) {
                continue;
            }
            $row['con'] = count($left) . ' de ' . $total;
            $row['hay'] = implode(', ', $left);
            $row['faltan'] = implode(', ', $missing);
            $row['demanda'] = $demand;
            $row['lectura'] = $demand > 0 ? array('Completar', 'info') : array('Liquidar', 'warning');
            unset($row['tallas']);
            $rows[] = $row;
        }
        $this->sortBy($rows, 'valor', 'quedan');

        return $this->result(
            'Modelos a los que solo les quedan tallas sueltas. «Completar» quiere decir que las tallas que faltan se vendían en esos días; «Liquidar», que no.',
            array($this->table('', array(
                'producto' => array('Producto', 'text'),
                'referencia' => array('Referencia', 'text'),
                'color' => array('Color', 'text'),
                'con' => array('Tallas con stock', 'text'),
                'hay' => array('Quedan', 'text'),
                'faltan' => array('Faltan', 'text'),
                'quedan' => array('Unidades', 'int'),
                'valor' => array('Valor a coste', 'money'),
                'lectura' => array('Qué hacer', 'state'),
            ), $rows))
        );
    }

    protected function soldOutRows($days, $min)
    {
        $sales = $this->sales($this->periodStart($days), date('Y-m-d'));
        $rows = array();
        foreach ($this->allStock() as $key => $row) {
            $sold = $this->units($sales, $key);
            if ($row['activo'] && $row['stock'] <= 0 && $sold >= $min) {
                $row['uds'] = $sold;
                $row['pedidos'] = $sales[$key]['pedidos'];
                $rows[$key] = $row;
            }
        }

        return $rows;
    }

    protected function reportAgotadas()
    {
        $rows = $this->soldOutRows($this->f['dias'], $this->f['min']);
        $last = $this->lastSales();
        foreach ($rows as $key => &$row) {
            $row['ultima'] = isset($last[$key]) ? $last[$key] : null;
        }
        unset($row);
        $this->sortBy($rows, 'uds');

        return $this->result('Lo que se está vendiendo y ahora mismo está a cero.', array($this->table('', array(
            'producto' => array('Producto', 'text'),
            'combinacion' => array('Combinación', 'text'),
            'referencia' => array('Referencia', 'text'),
            'stock' => array('Stock', 'int'),
            'uds' => array('Vendidas', 'int'),
            'pedidos' => array('Pedidos', 'int'),
            'ultima' => array('Última venta', 'date'),
        ), $rows)));
    }

    protected function restockRows($days, $cover)
    {
        $sales = $this->sales($this->periodStart($days), date('Y-m-d'));
        $rows = array();
        foreach ($this->allStock() as $key => $row) {
            $sold = $this->units($sales, $key);
            if (!$row['activo'] || $sold <= 0) {
                continue;
            }
            $target = (int) ceil(round($sold * $cover / $days, 4));
            if ($target > $row['stock']) {
                $row['uds'] = $sold;
                $row['objetivo'] = $target;
                $row['pedir'] = $target - $row['stock'];
                $row['importecoste'] = $row['pedir'] * (float) $row['coste'];
                $rows[$key] = $row;
            }
        }

        return $rows;
    }

    protected function reportReposicion()
    {
        $rows = $this->restockRows($this->f['dias'], $this->f['cubrir']);
        $this->sortBy($rows, 'pedir', 'uds');

        return $this->result(
            'Cuánto pedir de cada talla para cubrir ' . $this->f['cubrir'] . ' días al ritmo de venta de los últimos ' . $this->f['dias'] . '.',
            array($this->table('', array(
                'producto' => array('Producto', 'text'),
                'combinacion' => array('Combinación', 'text'),
                'referencia' => array('Referencia', 'text'),
                'uds' => array('Vendidas', 'int'),
                'stock' => array('Stock', 'int'),
                'objetivo' => array('Stock necesario', 'int'),
                'pedir' => array('Pedir', 'int'),
                'importecoste' => array('Coste', 'money'),
            ), $rows)),
            array(),
            $this->costNote($rows)
        );
    }

    protected function reportProveedor()
    {
        $rows = $this->restockRows($this->f['dias'], $this->f['cubrir']);
        $sizes = $this->attributes('talla');
        $colors = $this->attributes('color');
        $suppliers = $this->names('supplier');
        $references = array();
        if ($rows) {
            $ids = array();
            foreach ($rows as $row) {
                $ids[(int) $row['idp']] = true;
            }
            foreach ($this->query('SELECT `id_product`, `id_product_attribute`, `id_supplier`, `product_supplier_reference` AS ref
                FROM ' . $this->t('product_supplier') . ' WHERE `id_product` IN (' . implode(',', array_keys($ids)) . ')') as $row) {
                $references[$row['id_supplier']][$row['id_product'] . '-' . $row['id_product_attribute']] = $row['ref'];
            }
        }

        $flat = array();
        foreach ($rows as $key => $row) {
            $supplier = $this->f['prov'] ?: (int) $row['prov'];
            $row['proveedor'] = isset($suppliers[$supplier]) ? $suppliers[$supplier] : 'Sin proveedor';
            $row['refprov'] = '';
            foreach (array($key, $row['idp'] . '-0') as $try) {
                if (!empty($references[$supplier][$try])) {
                    $row['refprov'] = $references[$supplier][$try];
                    break;
                }
            }
            $row['talla'] = isset($sizes[$row['ipa']]) ? $sizes[$row['ipa']][1] : '';
            $row['color'] = isset($colors[$row['ipa']]) ? $colors[$row['ipa']][1] : '';
            $flat[] = $row;
        }
        usort($flat, function ($a, $b) {
            return strnatcasecmp(
                $a['proveedor'] . '|' . sprintf('%09d', $a['idp']) . '|' . $a['color'] . '|' . $a['talla'],
                $b['proveedor'] . '|' . sprintf('%09d', $b['idp']) . '|' . $b['color'] . '|' . $b['talla']
            );
        });

        $matrix = array();
        $units = 0;
        $cost = 0;
        foreach ($this->decorate($flat) as $row) {
            $name = $row['proveedor'];
            // Sin atributo de talla, cada combinación va en su propia línea para no mezclarlas
            $detail = $row['color'] !== '' ? $row['color'] : ($row['talla'] === '' && !empty($row['combinacion']) ? $row['combinacion'] : '');
            $size = $row['talla'] !== '' ? $row['talla'] : 'Única';
            $line = $row['idp'] . '|' . $detail;
            if (!isset($matrix[$name])) {
                $matrix[$name] = array('name' => $name, 'sizes' => array(), 'lines' => array(), 'units' => 0, 'cost' => 0);
            }
            if (!isset($matrix[$name]['lines'][$line])) {
                $matrix[$name]['lines'][$line] = array('product' => $row['producto'], 'reference' => $row['refprov'] !== '' ? $row['refprov'] : $row['referencia'], 'color' => $detail, 'cells' => array(), 'units' => 0, 'cost' => 0);
            }
            $matrix[$name]['sizes'][$size] = $size;
            $cells = &$matrix[$name]['lines'][$line]['cells'];
            $cells[$size] = (isset($cells[$size]) ? $cells[$size] : 0) + $row['pedir'];
            unset($cells);
            foreach (array('units' => $row['pedir'], 'cost' => $row['importecoste']) as $field => $value) {
                $matrix[$name][$field] += $value;
                $matrix[$name]['lines'][$line][$field] += $value;
            }
            $units += $row['pedir'];
            $cost += $row['importecoste'];
        }
        foreach ($matrix as &$supplier) {
            usort($supplier['sizes'], 'strnatcasecmp');
        }
        unset($supplier);

        $table = $this->table('', array(
            'proveedor' => array('Proveedor', 'text'),
            'refprov' => array('Referencia del proveedor', 'text'),
            'referencia' => array('Referencia', 'text'),
            'producto' => array('Producto', 'text'),
            'color' => array('Color', 'text'),
            'talla' => array('Talla', 'text'),
            'combinacion' => array('Combinación', 'text'),
            'pedir' => array('Unidades', 'int'),
            'coste' => array('Coste unidad', 'money'),
            'importecoste' => array('Coste total', 'money'),
        ), $flat);
        $table['hidden'] = true;

        $result = $this->result(
            'La reposición lista para pedir, separada por proveedor y con las tallas en columnas. Cubre ' . $this->f['cubrir'] . ' días al ritmo de los últimos ' . $this->f['dias'] . '.',
            array($table),
            array(array('Unidades por pedir', $units, 'int'), array('Coste del pedido', $cost, 'money')),
            $this->costNote($rows)
        );
        $result['matrix'] = $matrix;

        return $result;
    }

    protected function reportPerdidas()
    {
        $start = (string) Configuration::getGlobalValue('MIESTADISTICASZAPATOS_ROTURA_DESDE');
        $intro = 'Lo que se habría vendido si la talla no hubiera estado agotada, según lo que vendía al día cuando había stock.';
        $columns = array(
            'producto' => array('Producto', 'text'),
            'combinacion' => array('Combinación', 'text'),
            'referencia' => array('Referencia', 'text'),
            'sindias' => array('Días sin stock', 'int'),
            'ritmo' => array('Ventas al mes', 'dec'),
            'perdidas' => array('Unidades perdidas', 'dec'),
            'importeperdido' => array('Importe perdido', 'money'),
        );
        if (count($this->stockScopes()) > 1) {
            return $this->result($intro, array($this->table('', $columns, array())), array(), array('Cada tienda tiene su propio stock: elige una sola tienda arriba para ver este informe.'));
        }

        $today = date('Y-m-d');
        $to = min($this->f['hasta'], $today);
        $from = max($this->f['desde'], $start ?: $today);
        $notes = array('PrestaShop no guarda el stock de cada día, así que el módulo lo apunta desde el ' . $this->showDate($start ?: $today) . '. Es una estimación y mejora con las semanas.');
        $rows = array();
        if ($from <= $to) {
            $end = date('Y-m-d', strtotime($to . ' +1 day'));
            $rateFrom = date('Y-m-d', strtotime($to . ' -' . (self::RATE_DAYS - 1) . ' days'));
            $sales = $this->sales($rateFrom, $to);
            $stock = $this->stock();
            $out = array();
            foreach ($this->query('SELECT r.`id_product` AS idp, r.`id_product_attribute` AS ipa, r.`date_from`, r.`date_to`
                FROM ' . $this->t('miestadisticaszapatos_rotura') . ' r
                WHERE ' . $this->stockWhere('r') . ' AND r.`date_from` <= \'' . pSQL($to) . '\'
                AND (r.`date_to` IS NULL OR r.`date_to` > \'' . pSQL($rateFrom) . '\')') as $row) {
                $key = $row['idp'] . '-' . $row['ipa'];
                $close = $row['date_to'] !== null ? min($row['date_to'], $end) : $end;
                if (!isset($out[$key])) {
                    $out[$key] = array(0, 0);
                }
                // Días agotada dentro del periodo elegido y dentro del periodo del ritmo
                $out[$key][0] += max(0, $this->days(max($row['date_from'], $from), $close));
                $out[$key][1] += max(0, $this->days(max($row['date_from'], $rateFrom), $close));
            }
            foreach ($out as $key => $days) {
                $sold = $this->units($sales, $key);
                if (!$days[0] || $sold <= 0 || !isset($stock[$key]) || !$stock[$key]['activo']) {
                    continue;
                }
                $perDay = $sold / max(30, self::RATE_DAYS - $days[1]);
                $lost = $perDay * $days[0];
                if ($lost < 0.5) {
                    continue;
                }
                $rows[] = array(
                    'idp' => $stock[$key]['idp'],
                    'ipa' => $stock[$key]['ipa'],
                    'sindias' => $days[0],
                    'ritmo' => $perDay * 30,
                    'perdidas' => $lost,
                    'importeperdido' => $lost * $sales[$key]['importe'] / $sold,
                );
            }
            $this->sortBy($rows, 'importeperdido');
        }
        $units = 0;
        $amount = 0;
        foreach ($rows as $row) {
            $units += $row['perdidas'];
            $amount += $row['importeperdido'];
        }

        return $this->result($intro, array($this->table('', $columns, $rows)), array(
            array('Importe perdido', $amount, 'money', 'Estimado'),
            array('Unidades perdidas', $units, 'dec', 'Estimadas'),
        ), $notes);
    }

    /* ------------------------------------------------------------------ */
    /* Stock parado                                                        */
    /* ------------------------------------------------------------------ */

    /** Con stock, dadas de alta hace más de N días y sin ventas en ese tiempo */
    protected function idleRows($days)
    {
        $limit = $this->periodStart($days);
        $last = $this->lastSales();
        $rows = array();
        foreach ($this->stock() as $key => $row) {
            $row['ultima'] = isset($last[$key]) ? $last[$key] : null;
            if ($row['stock'] > 0 && $row['alta'] < $limit && ($row['ultima'] === null || $row['ultima'] < $limit)) {
                $rows[$key] = $row;
            }
        }

        return $rows;
    }

    protected function stockColumns()
    {
        return array(
            'producto' => array('Producto', 'text'),
            'combinacion' => array('Combinación', 'text'),
            'referencia' => array('Referencia', 'text'),
        ) + $this->stateColumn() + array(
            'stock' => array('Stock', 'int'),
            'valor' => array('Valor a coste', 'money'),
        );
    }

    /** Columna Activado/Desactivado, solo cuando el informe mezcla los dos */
    protected function stateColumn()
    {
        return $this->f['estado'] === 'todos' ? array('estadotexto' => array('Estado', 'state')) : array();
    }

    protected function sumValue(array $rows)
    {
        $units = 0;
        $value = 0;
        foreach ($rows as $row) {
            $units += $row['stock'];
            $value += $row['valor'];
        }

        return array(array('Unidades paradas', $units, 'int'), array('Valor a coste', $value, 'money'));
    }

    protected function reportSinventas()
    {
        $rows = $this->idleRows($this->f['dias']);
        $this->sortBy($rows, 'valor', 'stock');

        return $this->result(
            'Con stock y sin una sola venta en los últimos ' . $this->f['dias'] . ' días. No salen los productos creados en ese tiempo.',
            array($this->table('', $this->stockColumns() + array('ultima' => array('Última venta', 'date')), $rows)),
            $this->sumValue($rows),
            array_merge($this->inactiveNote(), $this->costNote($rows))
        );
    }

    protected function reportRotacion()
    {
        $limit = $this->periodStart($this->f['dias']);
        $sales = $this->sales($limit, date('Y-m-d'));
        $last = $this->lastSales();
        $rows = array();
        foreach ($this->stock() as $key => $row) {
            $sold = $this->units($sales, $key);
            if ($row['stock'] <= 0 || $sold >= $this->f['min'] || $row['alta'] >= $limit) {
                continue;
            }
            $row['uds'] = $sold;
            $row['ultima'] = isset($last[$key]) ? $last[$key] : null;
            $row['cobertura'] = $sold > 0 ? $row['stock'] * $this->f['dias'] / $sold : null;
            $rows[] = $row;
        }
        $this->sortBy($rows, 'valor', 'stock');

        return $this->result(
            'Con stock y menos de ' . $this->f['min'] . ' unidades vendidas en los últimos ' . $this->f['dias'] . ' días.',
            array($this->table('', $this->stockColumns() + array(
                'uds' => array('Vendidas', 'int'),
                'cobertura' => array('Días que durará', 'int'),
                'ultima' => array('Última venta', 'date'),
            ), $rows)),
            $this->sumValue($rows),
            array_merge($this->inactiveNote(), $this->costNote($rows))
        );
    }

    protected function reportAntiguedad()
    {
        $names = array('Hasta 3 meses', 'De 3 a 6 meses', 'De 6 a 12 meses', 'Más de un año');
        $summary = array();
        foreach ($names as $name) {
            $summary[] = array('tramo' => $name, 'stock' => 0, 'valor' => 0);
        }
        $last = $this->lastSales();
        $today = date('Y-m-d');
        $rows = array();
        $total = 0;
        foreach ($this->stock() as $key => $row) {
            if ($row['stock'] <= 0) {
                continue;
            }
            $row['ultima'] = isset($last[$key]) ? $last[$key] : null;
            $since = $row['ultima'] !== null ? $row['ultima'] : $row['alta'];
            $row['parado'] = strpos((string) $since, '0000') === 0 || !$since ? 9999 : max(0, $this->days(substr($since, 0, 10), $today));
            $index = $row['parado'] <= 90 ? 0 : ($row['parado'] <= 180 ? 1 : ($row['parado'] <= 365 ? 2 : 3));
            $row['tramo'] = $names[$index];
            $summary[$index]['stock'] += $row['stock'];
            $summary[$index]['valor'] += $row['valor'];
            $total += $row['valor'];
            $rows[] = $row;
        }
        foreach ($summary as &$line) {
            $line['pct'] = $this->percent($line['valor'], $total);
        }
        unset($line);
        $this->sortBy($rows, 'parado', 'valor');

        return $this->result(
            'Cuánto tiempo lleva parado el stock: desde la última venta o, si nunca se ha vendido, desde que se creó el producto.',
            array(
                $this->table('Por tramos', array(
                    'tramo' => array('Tiempo parado', 'text'),
                    'stock' => array('Unidades', 'int'),
                    'valor' => array('Valor a coste', 'money'),
                    'pct' => array('% del valor', 'pct'),
                ), $summary, false),
                $this->table('Detalle', $this->stockColumns() + array(
                    'parado' => array('Días parado', 'int'),
                    'tramo' => array('Tramo', 'text'),
                    'ultima' => array('Última venta', 'date'),
                ), $rows),
            ),
            array(),
            array_merge($this->inactiveNote(), $this->costNote($rows))
        );
    }

    protected function reportTemporada()
    {
        $rows = array();
        $stock = $this->stock();
        $products = array();
        foreach ($stock as $row) {
            $products[$row['idp']] = $row['estadotexto'];
        }
        foreach (array(0 => $this->sales($this->f['desde'], $this->f['hasta']), 1 => $stock) as $side => $source) {
            foreach ($source as $row) {
                $id = $row['idp'];
                if (!isset($products[$id])) {
                    // Borrado o fuera del filtro de activados y desactivados
                    continue;
                }
                if (!isset($rows[$id])) {
                    $rows[$id] = array('idp' => $id, 'nombre' => isset($row['nombre']) ? $row['nombre'] : '', 'uds' => 0, 'stock' => 0, 'valor' => 0, 'estadotexto' => $products[$id]);
                }
                if ($side === 0) {
                    $rows[$id]['uds'] += (int) $row['uds'];
                } else {
                    $rows[$id]['stock'] += max(0, $row['stock']);
                    $rows[$id]['valor'] += $row['valor'];
                }
            }
        }
        $out = array();
        $sold = 0;
        $left = 0;
        $value = 0;
        foreach ($rows as $row) {
            $sold += $row['uds'];
            $left += $row['stock'];
            $value += $row['valor'];
            if ($row['stock'] <= 0) {
                continue;
            }
            $row['pct'] = $this->percent($row['uds'], $row['uds'] + $row['stock']);
            if ($row['pct'] < 40) {
                $row['lectura'] = array('Rebajar ya', 'danger');
            } elseif ($row['pct'] < 70) {
                $row['lectura'] = array('Vigilar', 'warning');
            } else {
                $row['lectura'] = array('Va bien', 'success');
            }
            $out[] = $row;
        }
        usort($out, function ($a, $b) {
            if ((int) floor($a['pct'] / 10) !== (int) floor($b['pct'] / 10)) {
                return $a['pct'] < $b['pct'] ? -1 : 1;
            }

            return $a['valor'] == $b['valor'] ? 0 : ($a['valor'] < $b['valor'] ? 1 : -1);
        });

        return $this->result(
            'Qué parte de cada modelo se ha vendido en la temporada. Pon las fechas de la temporada y su categoría. Los modelos agotados no salen.',
            array($this->table('', array(
                'producto' => array('Producto', 'text'),
                'referencia' => array('Referencia', 'text'),
            ) + $this->stateColumn() + array(
                'uds' => array('Vendidas', 'int'),
                'stock' => array('Quedan', 'int'),
                'pct' => array('% vendido', 'pct'),
                'valor' => array('Valor a coste', 'money'),
                'lectura' => array('Qué hacer', 'state'),
            ), $out)),
            array(
                array('Vendido de la temporada', $this->percent($sold, $sold + $left), 'pct'),
                array('Unidades que quedan', $left, 'int'),
                array('Valor a coste', $value, 'money'),
            ),
            array_merge(array('Menos del 40 % vendido: rebajar ya. Entre el 40 y el 70 %: vigilar.'), $this->inactiveNote())
        );
    }

    /* ------------------------------------------------------------------ */
    /* Ficha de un producto                                                */
    /* ------------------------------------------------------------------ */

    protected function reportFicha()
    {
        $this->f['ficha'] = max(1, (int) Tools::getValue('mez_ficha'));
        $sales = $this->sales($this->f['desde'], $this->f['hasta']);
        $last = $this->lastSales();
        $stock = $this->stock();
        $units = 0;
        $amount = 0;
        foreach ($sales as $row) {
            $units += $row['uds'];
            $amount += $row['importe'];
        }
        $rows = array();
        $left = 0;
        foreach ($stock as $key => $row) {
            $row['uds'] = $this->units($sales, $key);
            $row['pct'] = $this->percent($row['uds'], $units);
            $row['ultima'] = isset($last[$key]) ? $last[$key] : null;
            $left += max(0, $row['stock']);
            $rows[] = $row;
        }
        $rows = $this->decorate($rows);
        usort($rows, function ($a, $b) {
            return strnatcasecmp(isset($a['combinacion']) ? $a['combinacion'] : '', isset($b['combinacion']) ? $b['combinacion'] : '');
        });
        $months = array();
        foreach (array_reverse($this->salesBy('DATE_FORMAT(o.`date_add`, \'%Y-%m\')', date('Y-m-01', strtotime(date('Y-m-01') . ' -23 months')), date('Y-m-d')), true) as $month => $row) {
            $row['mes'] = substr($month, 5, 2) . '/' . substr($month, 0, 4);
            $months[] = $row;
        }
        $result = $this->result('Ventas y stock de este producto, talla a talla.', array(
            $this->table('Por combinación', array(
                'combinacion' => array('Combinación', 'text'),
                'referencia' => array('Referencia', 'text'),
                'uds' => array('Vendidas', 'int'),
                'pct' => array('% de las ventas', 'pct'),
                'stock' => array('Stock', 'int'),
                'ultima' => array('Última venta', 'date'),
            ), $rows),
            $this->table('Por mes, últimos dos años', array(
                'mes' => array('Mes', 'text'),
                'uds' => array('Unidades', 'int'),
                'pedidos' => array('Pedidos', 'int'),
                'importe' => array('Importe', 'money'),
            ), $months, false),
        ), array(
            array('Unidades', $units, 'int'),
            array('Importe', $amount, 'money'),
            array('Stock', $left, 'int'),
        ));
        $result['title'] = $rows ? $rows[0]['producto'] : 'Producto no encontrado';

        return $result;
    }
}
