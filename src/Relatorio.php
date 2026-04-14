<?php

/**
 * -------------------------------------------------------------------------
 * slareporttrego plugin for GLPI
 * -------------------------------------------------------------------------
 */

class PluginSlareporttregoRelatorio extends CommonGLPI
{
    public static function getTypeName($nb = 0): string
    {
        return 'TRE-GO: Relatorios';
    }

    public static function getMenuName(): string
    {
        return 'TRE-GO: Relatorios';
    }

    public static function canView(): bool
    {
        return Session::haveRight('ticket', READ);
    }

    public static function getSearchURL($full = true): string
    {
        $base = Plugin::getWebDir('slareporttrego', $full);
        return $base . '/front/relatorio.php';
    }

    public static function getIcon()
    {
        return 'ti ti-file-spreadsheet';
    }
}
