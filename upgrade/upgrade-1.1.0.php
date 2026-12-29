<?php
/**
 * 1.0.0 -> 1.1.0: quita la entrada del menú y los archivos antiguos, crea la tabla
 * de tallas agotadas y registra los hooks.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_0($module)
{
    foreach (Db::getInstance()->executeS('SELECT `id_tab` FROM `' . _DB_PREFIX_ . 'tab` WHERE `class_name` = \'AdminMiEstadisticasZapatos\'') ?: array() as $row) {
        $tab = new Tab((int) $row['id_tab']);
        if (Validate::isLoadedObject($tab)) {
            $tab->delete();
        }
    }

    $dir = _PS_MODULE_DIR_ . $module->name . '/';
    foreach (array('controllers/admin/AdminMiEstadisticasZapatosController.php', 'views/templates/admin/configure.tpl') as $file) {
        if (file_exists($dir . $file)) {
            @unlink($dir . $file);
        }
    }

    return $module->installData() && $module->getUpdater()->registerHooks();
}
