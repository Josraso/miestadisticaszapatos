<?php
/**
 * Mi Estadísticas Zapatos: ventas, stock y compras por talla y color.
 *
 * Compatible con PrestaShop 1.7 a 9.2 y PHP 5.6 a 8.x.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/MiestadisticaszapatosUpdater.php';
require_once dirname(__FILE__) . '/classes/MiestadisticaszapatosReports.php';

class Miestadisticaszapatos extends Module
{
    /** Filas por página en pantalla (el CSV las lleva todas) */
    const PER_PAGE = 50;

    public function __construct()
    {
        $this->name = 'miestadisticaszapatos';
        $this->tab = 'analytics_stats';
        $this->version = '1.3.0';
        $this->author = 'josra';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = array('min' => '1.7.0.0', 'max' => _PS_VERSION_);
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Mi Estadísticas Zapatos');
        $this->description = $this->l('Qué tallas se venden, cuáles sobran y qué hay que pedir al proveedor.');
        $this->confirmUninstall = $this->l('¿Seguro que quieres desinstalar el módulo? Se borrará el historial de tallas agotadas.');
    }

    /* ------------------------------------------------------------------ */
    /* Instalación                                                         */
    /* ------------------------------------------------------------------ */

    public function install()
    {
        return parent::install()
            && $this->installData()
            && $this->getUpdater()->registerHooks();
    }

    public function uninstall()
    {
        $this->getUpdater()->notifyUninstall();

        foreach (array('_UPD_TS', '_UPD_INFO', '_UPD_SU', '_UPD_LT', '_TALLA', '_COLOR', '_ESTADO', '_ROTURA_DESDE', '_ROTURA_DIA') as $key) {
            Configuration::deleteByName('MIESTADISTICASZAPATOS' . $key);
        }
        Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'miestadisticaszapatos_rotura`');

        return parent::uninstall();
    }

    /**
     * Tabla del historial de tallas agotadas y detección de los atributos de talla y color.
     * Se puede llamar las veces que haga falta: solo crea lo que no existe.
     */
    public function installData()
    {
        $ok = Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'miestadisticaszapatos_rotura` (
            `id_rotura` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_product` INT(11) UNSIGNED NOT NULL,
            `id_product_attribute` INT(11) UNSIGNED NOT NULL DEFAULT 0,
            `id_shop` INT(11) UNSIGNED NOT NULL DEFAULT 0,
            `id_shop_group` INT(11) UNSIGNED NOT NULL DEFAULT 0,
            `date_from` DATE NOT NULL,
            `date_to` DATE NULL DEFAULT NULL,
            PRIMARY KEY (`id_rotura`),
            KEY `producto` (`id_product`, `id_product_attribute`),
            KEY `date_to` (`date_to`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8');

        if (Configuration::getGlobalValue('MIESTADISTICASZAPATOS_TALLA') === false) {
            $this->detectGroups();
        }

        return (bool) $ok;
    }

    /**
     * Primera propuesta de atributo de talla y de color. Luego se cambia en Ajustes.
     */
    protected function detectGroups()
    {
        $size = 0;
        $color = 0;
        $groups = Db::getInstance()->executeS('SELECT ag.`id_attribute_group`, ag.`is_color_group`, agl.`name`
            FROM `' . _DB_PREFIX_ . 'attribute_group` ag
            INNER JOIN `' . _DB_PREFIX_ . 'attribute_group_lang` agl ON agl.`id_attribute_group` = ag.`id_attribute_group`
            ORDER BY ag.`position`, ag.`id_attribute_group`');
        foreach ($groups ?: array() as $group) {
            if (!$color && ($group['is_color_group'] || preg_match('/colou?r/iu', $group['name']))) {
                $color = (int) $group['id_attribute_group'];
            } elseif (!$size && !$group['is_color_group'] && preg_match('/talla|n[uú]mero|size|taille|tamanho/iu', $group['name'])) {
                $size = (int) $group['id_attribute_group'];
            }
        }
        Configuration::updateGlobalValue('MIESTADISTICASZAPATOS_TALLA', $size);
        Configuration::updateGlobalValue('MIESTADISTICASZAPATOS_COLOR', $color);
    }

    /* ------------------------------------------------------------------ */
    /* Hooks y actualizador                                                */
    /* ------------------------------------------------------------------ */

    public function getUpdater()
    {
        return new MiestadisticaszapatosUpdater($this);
    }

    /** Aviso periódico al servidor de actualizaciones y anotación diaria de tallas agotadas */
    public function hookActionAdminControllerSetMedia($params)
    {
        $this->getUpdater()->maybePing();

        if ($this->active) {
            $this->trackStockouts();
        }
    }

    /** PS 8.1+: la versión nueva aparece en Gestor de módulos > Actualizaciones */
    public function hookActionListModules($params)
    {
        return $this->getUpdater()->getNativeModuleList();
    }

    /**
     * Una vez al día, al entrar en el back-office: apunta qué tallas están a cero y cierra
     * las que han vuelto a tener stock. Es lo que permite calcular las ventas perdidas.
     */
    public function trackStockouts()
    {
        $today = date('Y-m-d');
        if ((string) Configuration::getGlobalValue('MIESTADISTICASZAPATOS_ROTURA_DIA') === $today) {
            return;
        }

        try {
            // Se marca antes, para que dos páginas a la vez no lo hagan dos veces
            Configuration::updateGlobalValue('MIESTADISTICASZAPATOS_ROTURA_DIA', $today);
            if (!Configuration::getGlobalValue('MIESTADISTICASZAPATOS_ROTURA_DESDE')) {
                Configuration::updateGlobalValue('MIESTADISTICASZAPATOS_ROTURA_DESDE', $today);
            }

            $db = Db::getInstance();
            $table = '`' . _DB_PREFIX_ . 'miestadisticaszapatos_rotura`';
            $same = 'sa.`id_product` = r.`id_product` AND sa.`id_product_attribute` = r.`id_product_attribute`
                AND sa.`id_shop` = r.`id_shop` AND sa.`id_shop_group` = r.`id_shop_group`';

            $db->execute('UPDATE ' . $table . ' r
                LEFT JOIN `' . _DB_PREFIX_ . 'stock_available` sa ON ' . $same . '
                LEFT JOIN `' . _DB_PREFIX_ . 'product` p ON p.`id_product` = r.`id_product`
                SET r.`date_to` = \'' . pSQL($today) . '\'
                WHERE r.`date_to` IS NULL AND (sa.`id_stock_available` IS NULL OR sa.`quantity` > 0 OR p.`id_product` IS NULL OR p.`active` = 0)');

            $db->execute('INSERT INTO ' . $table . ' (`id_product`, `id_product_attribute`, `id_shop`, `id_shop_group`, `date_from`)
                SELECT sa.`id_product`, sa.`id_product_attribute`, sa.`id_shop`, sa.`id_shop_group`, \'' . pSQL($today) . '\'
                FROM `' . _DB_PREFIX_ . 'stock_available` sa
                INNER JOIN `' . _DB_PREFIX_ . 'product` p ON p.`id_product` = sa.`id_product` AND p.`active` = 1 AND p.`is_virtual` = 0
                LEFT JOIN ' . $table . ' r ON ' . $same . ' AND r.`date_to` IS NULL
                WHERE sa.`quantity` <= 0 AND r.`id_rotura` IS NULL
                AND (sa.`id_product_attribute` > 0 OR NOT EXISTS (
                    SELECT 1 FROM `' . _DB_PREFIX_ . 'product_attribute` pa WHERE pa.`id_product` = sa.`id_product`
                ))');

            $db->execute('DELETE FROM ' . $table . ' WHERE `date_to` < \'' . pSQL(date('Y-m-d', strtotime('-2 years'))) . '\'');
        } catch (Exception $e) {
            // El back-office nunca debe fallar por esto
        } catch (Throwable $e) {
        }
    }

    /* ------------------------------------------------------------------ */
    /* Configuración: informes                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Dirección de la configuración del módulo, válida para GET y POST en todas las versiones.
     */
    public function getModuleUrl($extra = array())
    {
        if (version_compare(_PS_VERSION_, '9.0.0', '>=')) {
            return $this->context->link->getAdminLink('AdminModules', true, array_merge(array(
                'route' => 'admin_module_configure_action',
                'module_name' => $this->name,
            ), $extra));
        }

        return Tools::getShopDomainSsl(true) . __PS_BASE_URI__ . basename(_PS_ADMIN_DIR_) . '/index.php?' . http_build_query(array_merge(array(
            'controller' => 'AdminModules',
            'configure' => $this->name,
            'token' => Tools::getAdminTokenLite('AdminModules'),
        ), $extra), '', '&');
    }

    public function getContent()
    {
        $updater = $this->getUpdater();
        $output = $updater->processRequest();

        // Por si el módulo se subió por FTP: tabla, ajustes y primera anotación
        $this->installData();
        $this->trackStockouts();

        if (Tools::isSubmit('submitMezAjustes')) {
            Configuration::updateGlobalValue('MIESTADISTICASZAPATOS_TALLA', (int) Tools::getValue('MIESTADISTICASZAPATOS_TALLA'));
            Configuration::updateGlobalValue('MIESTADISTICASZAPATOS_COLOR', (int) Tools::getValue('MIESTADISTICASZAPATOS_COLOR'));
            $state = (string) Tools::getValue('MIESTADISTICASZAPATOS_ESTADO');
            Configuration::updateGlobalValue('MIESTADISTICASZAPATOS_ESTADO', in_array($state, MiestadisticaszapatosReports::$states, true) ? $state : 'activos');
            $output .= $this->displayConfirmation('Ajustes guardados.');
        }

        $reports = new MiestadisticaszapatosReports($this->context);
        $list = $reports->getList();
        $current = (string) Tools::getValue('mez_informe', 'resumen');
        if ($current !== 'ajustes' && $current !== 'ficha' && !isset($list[$current])) {
            $current = 'resumen';
        }

        if ($current === 'ajustes') {
            $body = $this->renderTabs($list, $current, $reports) . $this->renderSettings();
        } else {
            $result = $reports->run($current);
            if (Tools::getValue('mez_csv')) {
                $this->exportCsv($reports, $result, $current);
            }
            if (!(int) Configuration::getGlobalValue('MIESTADISTICASZAPATOS_TALLA')) {
                $output .= $this->displayWarning('No se ha encontrado el atributo de talla. Elígelo en la pestaña Ajustes para que funcionen los informes por talla.');
            }
            $body = $this->renderTabs($list, $current, $reports) . $this->renderReport($reports, $result, $current, $list);
        }

        $info = $updater->getInfo();
        $panel = $updater->renderPanel();

        return !empty($info['update_available']) ? $output . $panel . $body : $output . $body . $panel;
    }

    protected function fetchTemplate($name, array $vars)
    {
        $this->context->smarty->assign($vars);

        return $this->context->smarty->fetch(_PS_MODULE_DIR_ . $this->name . '/views/templates/admin/' . $name . '.tpl');
    }

    protected function renderTabs(array $list, $current, $reports)
    {
        $groups = array();
        foreach ($list as $key => $report) {
            $groups[$report['group']][] = array(
                'title' => $report['title'],
                'active' => $key === $current,
                'url' => $this->getModuleUrl(array_merge($reports->getSharedParams(), array('mez_informe' => $key))),
            );
        }

        return $this->fetchTemplate('tabs', array(
            'mez_groups' => $groups,
            'mez_settings_url' => $this->getModuleUrl(array('mez_informe' => 'ajustes')),
            'mez_settings_active' => $current === 'ajustes',
        ));
    }

    protected function renderReport($reports, array $result, $current, array $list)
    {
        $params = array_merge($reports->getParams($current), array('mez_informe' => $current));
        $page = max(1, (int) Tools::getValue('mez_pag', 1));
        $tables = array();
        $pages = 1;

        foreach ($result['tables'] as $table) {
            if (!empty($table['hidden'])) {
                continue;
            }
            $total = count($table['rows']);
            $rows = $table['rows'];
            $main = !empty($table['main']);
            if ($main) {
                $pages = max(1, (int) ceil($total / self::PER_PAGE));
                $page = min($page, $pages);
                $rows = array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
            }
            $tables[] = array(
                'title' => $table['title'],
                'columns' => $table['columns'],
                'rows' => $this->formatRows($reports->decorate($rows), $table['columns'], $reports),
                'total' => $total,
                'main' => $main,
            );
        }

        $tiles = array();
        foreach ($result['tiles'] as $tile) {
            $tiles[] = array(
                'label' => $tile[0],
                'value' => $this->formatValue($tile[1], $tile[2]),
                'note' => isset($tile[3]) ? $tile[3] : '',
            );
        }
        $matrix = array();
        foreach ($result['matrix'] as $supplier) {
            $supplier['cost'] = $this->formatValue($supplier['cost'], 'money');
            foreach ($supplier['lines'] as &$line) {
                $line['cost'] = $this->formatValue($line['cost'], 'money');
            }
            unset($line);
            $matrix[] = $supplier;
        }

        // En un formulario GET se pierde lo que lleve la dirección: va en campos ocultos
        $parts = explode('?', $this->getModuleUrl(array('mez_informe' => $current)), 2);
        $hidden = array();
        parse_str(isset($parts[1]) ? $parts[1] : '', $hidden);
        if ($current === 'ficha') {
            $hidden['mez_ficha'] = (int) Tools::getValue('mez_ficha');
        }

        $links = array();
        for ($i = max(1, $page - 4); $i <= min($pages, $page + 4); ++$i) {
            $links[] = array('n' => $i, 'active' => $i === $page, 'url' => $this->getModuleUrl(array_merge($params, array('mez_pag' => $i))));
        }

        if (method_exists($this->context->controller, 'addJqueryUI')) {
            $this->context->controller->addJqueryUI('ui.datepicker');
        }

        return $this->fetchTemplate('report', array(
            'mez_title' => isset($list[$current]) ? $list[$current]['title'] : $result['title'],
            'mez_intro' => $result['intro'],
            'mez_notes' => $result['notes'],
            'mez_tiles' => $tiles,
            'mez_tables' => $tables,
            'mez_matrix' => $matrix,
            'mez_fields' => $reports->getFields($current),
            'mez_action' => $parts[0],
            'mez_hidden' => $hidden,
            'mez_csv_url' => $this->getModuleUrl(array_merge($params, array('mez_csv' => 1))),
            'mez_has_csv' => $this->mainTable($result) !== null,
            'mez_page' => $page,
            'mez_pages' => $pages,
            'mez_links' => $links,
            'mez_prev' => $page > 1 ? $this->getModuleUrl(array_merge($params, array('mez_pag' => $page - 1))) : '',
            'mez_next' => $page < $pages ? $this->getModuleUrl(array_merge($params, array('mez_pag' => $page + 1))) : '',
        ));
    }

    /** Tabla principal del informe con datos, o null */
    protected function mainTable(array $result)
    {
        foreach ($result['tables'] as $table) {
            if (!empty($table['main']) && $table['rows']) {
                return $table;
            }
        }

        return null;
    }

    protected function formatRows(array $rows, array $columns, $reports)
    {
        $out = array();
        foreach ($rows as $row) {
            $cells = array();
            foreach ($columns as $key => $column) {
                $value = isset($row[$key]) ? $row[$key] : null;
                $cell = array('text' => $this->formatValue($value, $column[1]), 'class' => '', 'url' => '', 'num' => in_array($column[1], array('int', 'dec', 'money', 'pct', 'points'), true));
                if ($column[1] === 'state' && is_array($value)) {
                    $cell['class'] = 'label label-' . $value[1];
                }
                if ($key === 'producto' && !empty($row['idp']) && !empty($row['existe'])) {
                    $cell['url'] = $this->getModuleUrl(array_merge($reports->getSharedParams(), array('mez_informe' => 'ficha', 'mez_ficha' => (int) $row['idp'])));
                }
                $cells[] = $cell;
            }
            $out[] = $cells;
        }

        return $out;
    }

    protected function formatValue($value, $type)
    {
        if ($type === 'state') {
            return is_array($value) ? $value[0] : '';
        }
        if ($value === null || $value === '') {
            return $type === 'date' ? 'Nunca' : '-';
        }
        switch ($type) {
            case 'int':
                return number_format((float) $value, 0, ',', '.');
            case 'dec':
                return number_format((float) $value, 1, ',', '.');
            case 'pct':
                return number_format((float) $value, 1, ',', '.') . ' %';
            case 'points':
                return ($value > 0 ? '+' : '') . number_format((float) $value, 1, ',', '.');
            case 'date':
                return date('d/m/Y', strtotime($value));
            case 'money':
                // Los importes ya vienen en la moneda por defecto de la tienda
                $currency = Currency::getDefaultCurrency();
                if (method_exists($this->context, 'getCurrentLocale') && $this->context->getCurrentLocale()) {
                    return $this->context->getCurrentLocale()->formatPrice((float) $value, $currency->iso_code);
                }

                return Tools::displayPrice((float) $value, $currency);
        }

        return (string) $value;
    }

    protected function exportCsv($reports, array $result, $current)
    {
        $table = $this->mainTable($result);
        if ($table === null) {
            return;
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $this->name . '_' . $current . '_' . date('Y-m-d') . '.csv"');
        header('Cache-Control: max-age=0');

        $handle = fopen('php://output', 'w');
        fwrite($handle, "\xEF\xBB\xBF");
        $titles = array();
        foreach ($table['columns'] as $column) {
            $titles[] = $column[0];
        }
        fputcsv($handle, $titles, ';', '"', '\\');

        foreach (array_chunk($table['rows'], 500) as $chunk) {
            foreach ($reports->decorate($chunk) as $row) {
                $line = array();
                foreach ($table['columns'] as $key => $column) {
                    $value = isset($row[$key]) ? $row[$key] : '';
                    if (in_array($column[1], array('money', 'pct', 'dec', 'points'), true)) {
                        $value = $value === '' ? '' : number_format((float) $value, 2, ',', '');
                    } elseif ($column[1] === 'int') {
                        $value = $value === '' ? '' : (int) $value;
                    } else {
                        $value = $this->formatValue($value, $column[1]);
                        // Que Excel no interprete un nombre como fórmula
                        if ($value !== '-' && preg_match('/^[=+\-@\t\r]/', $value)) {
                            $value = "'" . $value;
                        }
                    }
                    $line[] = $value;
                }
                fputcsv($handle, $line, ';', '"', '\\');
            }
        }
        fclose($handle);
        exit;
    }

    /* ------------------------------------------------------------------ */
    /* Ajustes                                                             */
    /* ------------------------------------------------------------------ */

    protected function renderSettings()
    {
        $options = array(array('id' => 0, 'name' => 'Ninguno'));
        $groups = AttributeGroup::getAttributesGroups((int) $this->context->language->id);
        foreach ($groups ?: array() as $group) {
            $options[] = array('id' => (int) $group['id_attribute_group'], 'name' => $group['name']);
        }
        $query = array('query' => $options, 'id' => 'id', 'name' => 'name');
        $states = array();
        foreach (MiestadisticaszapatosReports::stateNames() as $id => $name) {
            $states[] = array('id' => $id, 'name' => $name);
        }

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = $this->getModuleUrl(array('mez_informe' => 'ajustes'));
        $helper->default_form_language = (int) $this->context->language->id;
        $helper->submit_action = 'submitMezAjustes';
        $helper->fields_value = array(
            'MIESTADISTICASZAPATOS_TALLA' => (int) Configuration::getGlobalValue('MIESTADISTICASZAPATOS_TALLA'),
            'MIESTADISTICASZAPATOS_COLOR' => (int) Configuration::getGlobalValue('MIESTADISTICASZAPATOS_COLOR'),
            'MIESTADISTICASZAPATOS_ESTADO' => (string) Configuration::getGlobalValue('MIESTADISTICASZAPATOS_ESTADO') ?: 'activos',
        );

        return $helper->generateForm(array(array('form' => array(
            'legend' => array('title' => 'Ajustes', 'icon' => 'icon-cogs'),
            'input' => array(
                array(
                    'type' => 'select',
                    'label' => 'Atributo de talla',
                    'name' => 'MIESTADISTICASZAPATOS_TALLA',
                    'desc' => 'El atributo de tus combinaciones que lleva la talla o el número.',
                    'options' => $query,
                ),
                array(
                    'type' => 'select',
                    'label' => 'Atributo de color',
                    'name' => 'MIESTADISTICASZAPATOS_COLOR',
                    'desc' => 'Si cada color es un producto distinto, déjalo en Ninguno.',
                    'options' => $query,
                ),
                array(
                    'type' => 'select',
                    'label' => 'Stock de productos',
                    'name' => 'MIESTADISTICASZAPATOS_ESTADO',
                    'desc' => 'Qué productos cuentan en los informes de stock. En cada informe se puede cambiar sobre la marcha.',
                    'options' => array('query' => $states, 'id' => 'id', 'name' => 'name'),
                ),
            ),
            'submit' => array('title' => 'Guardar'),
        ))));
    }
}
