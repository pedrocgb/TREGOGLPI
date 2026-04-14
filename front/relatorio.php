<?php

/**
 * -------------------------------------------------------------------------
 * slareporttrego plugin for GLPI
 * -------------------------------------------------------------------------
 */

include('../../../inc/includes.php');

Session::checkLoginUser();

if (!PluginSlareporttregoRelatorio::canView()) {
    Html::displayRightError();
}

$web_dir = Plugin::getWebDir('slareporttrego');
$page_url = $web_dir . '/front/relatorio.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['salvar_calendario'])) {
    Session::checkCSRF($_POST);

    $group_id = (int) ($_POST['groups_id_cfg'] ?? 0);
    $calendar_id = (int) ($_POST['calendars_id_cfg'] ?? 0);

    $saved = PluginSlareporttregoAssignStageTracker::saveGroupCalendar($group_id, $calendar_id);
    if ($saved) {
        Session::addMessageAfterRedirect('Configuração de jornada salva com sucesso.', false, INFO);
    } else {
        Session::addMessageAfterRedirect('Não foi possível salvar a configuração de jornada.', false, ERROR);
    }

    Html::redirect($page_url);
}

$tz = new DateTimeZone('America/Sao_Paulo');
$today = new DateTimeImmutable('now', $tz);
$groups = PluginSlareporttregoAssignStageTracker::getAvailableGroups();
$calendars = PluginSlareporttregoAssignStageTracker::getAvailableCalendars();
$mappings = PluginSlareporttregoAssignStageTracker::getGroupCalendarMappings();

$default_group_id = isset($groups[0]['id']) ? (int) $groups[0]['id'] : 0;
$selected_group_id = (int) ($_GET['groups_id'] ?? $default_group_id);
$selected_config_group_id = (int) ($_GET['groups_id_cfg'] ?? $selected_group_id);
$selected_calendar_id = PluginSlareporttregoAssignStageTracker::getGroupCalendarId($selected_config_group_id);

$date_from_default = $today->modify('-7 days')->format('Y-m-d');
$date_to_default = $today->format('Y-m-d');

Html::header('TRE-GO: Relatorios', $_SERVER['PHP_SELF'], 'tools', 'pluginslareporttregorelatorio');

echo "<link rel='stylesheet' href='" . $web_dir . "/css/relatorio.css?v=" . PLUGIN_SLAREPORTTREGO_VERSION . "'>";

echo "<div class='slareporttrego-wrap'>";
echo "  <div class='card slareporttrego-hero mb-3'>";
echo "    <div class='card-body'>";
echo "      <h1 class='slareporttrego-title'>TRE-GO: Relatorios</h1>";
echo "      <p class='slareporttrego-subtitle'>Relatório de SLA de atribuição por grupo, com cálculo em horário útil.</p>";
echo "    </div>";
echo "  </div>";

echo "  <div class='row g-3'>";
echo "    <div class='col-12 col-xl-7'>";
echo "      <div class='card h-100'>";
echo "        <div class='card-header'><strong>SLA Report</strong></div>";
echo "        <div class='card-body'>";
echo "          <form method='post' action='" . $web_dir . "/front/export.php'>";
echo                Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
echo "            <div class='row g-3'>";
echo "              <div class='col-12'>";
echo "                <label class='form-label' for='titulo'>Título</label>";
echo "                <input class='form-control' type='text' id='titulo' name='titulo' value='Relatório SLA de Atribuição'>";
echo "              </div>";
echo "              <div class='col-12 col-lg-6'>";
echo "                <label class='form-label' for='groups_id'>Grupo</label>";
echo "                <select class='form-select' id='groups_id' name='groups_id' required>";
echo "                  <option value=''>Selecione...</option>";
foreach ($groups as $group) {
    $group_id = (int) ($group['id'] ?? 0);
    $group_name = Html::entities_deep((string) ($group['name'] ?? ''));
    $selected = $group_id === $selected_group_id ? " selected" : "";
    echo "                  <option value='" . $group_id . "'" . $selected . ">" . $group_name . "</option>";
}
echo "                </select>";
echo "              </div>";
echo "              <div class='col-6 col-lg-3'>";
echo "                <label class='form-label' for='date_from'>Data inicial</label>";
echo "                <input class='form-control' type='date' id='date_from' name='date_from' value='" . $date_from_default . "' required>";
echo "              </div>";
echo "              <div class='col-6 col-lg-3'>";
echo "                <label class='form-label' for='date_to'>Data final</label>";
echo "                <input class='form-control' type='date' id='date_to' name='date_to' value='" . $date_to_default . "' required>";
echo "              </div>";
echo "              <div class='col-12 d-flex justify-content-end'>";
echo "                <button class='btn btn-primary slareporttrego-generate' type='submit' name='gerar_csv' value='1'>Gerar CSV</button>";
echo "              </div>";
echo "            </div>";
echo "          </form>";
echo "        </div>";
echo "      </div>";
echo "    </div>";

echo "    <div class='col-12 col-xl-5'>";
echo "      <div class='card h-100'>";
echo "        <div class='card-header'><strong>Jornada por Grupo</strong></div>";
echo "        <div class='card-body'>";
echo "          <p class='slareporttrego-note'>Defina o calendário útil por grupo. O prazo de 1 hora útil será pausado fora do horário do calendário.</p>";
echo "          <form method='post' action='" . $page_url . "' class='mb-3'>";
echo                Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
echo "            <div class='row g-2'>";
echo "              <div class='col-12'>";
echo "                <label class='form-label' for='groups_id_cfg'>Grupo</label>";
echo "                <select class='form-select' id='groups_id_cfg' name='groups_id_cfg' required>";
foreach ($groups as $group) {
    $group_id = (int) ($group['id'] ?? 0);
    $group_name = Html::entities_deep((string) ($group['name'] ?? ''));
    $selected = $group_id === $selected_config_group_id ? " selected" : "";
    echo "                  <option value='" . $group_id . "'" . $selected . ">" . $group_name . "</option>";
}
echo "                </select>";
echo "              </div>";
echo "              <div class='col-12'>";
echo "                <label class='form-label' for='calendars_id_cfg'>Calendário de serviço</label>";
echo "                <select class='form-select' id='calendars_id_cfg' name='calendars_id_cfg'>";
echo "                  <option value='0'>Sem calendário específico (24x7 / fallback da entidade)</option>";
foreach ($calendars as $calendar) {
    $calendar_id = (int) ($calendar['id'] ?? 0);
    $calendar_name = Html::entities_deep((string) ($calendar['name'] ?? ''));
    $selected = $calendar_id === $selected_calendar_id ? " selected" : "";
    echo "                  <option value='" . $calendar_id . "'" . $selected . ">" . $calendar_name . "</option>";
}
echo "                </select>";
echo "              </div>";
echo "              <div class='col-12 d-flex justify-content-end'>";
echo "                <button class='btn btn-outline-primary' type='submit' name='salvar_calendario' value='1'>Salvar jornada</button>";
echo "              </div>";
echo "            </div>";
echo "          </form>";

echo "          <div class='table-responsive'>";
echo "            <table class='table table-sm table-striped align-middle'>";
echo "              <thead><tr><th>Grupo</th><th>Calendário</th></tr></thead>";
echo "              <tbody>";
if (count($mappings) === 0) {
    echo "                <tr><td colspan='2' class='text-muted'>Nenhum mapeamento salvo.</td></tr>";
} else {
    foreach ($mappings as $mapping) {
        echo "                <tr>";
        echo "                  <td>" . Html::entities_deep((string) ($mapping['group_name'] ?? '')) . "</td>";
        echo "                  <td>" . Html::entities_deep((string) ($mapping['calendar_name'] ?? '')) . "</td>";
        echo "                </tr>";
    }
}
echo "              </tbody>";
echo "            </table>";
echo "          </div>";
echo "        </div>";
echo "      </div>";
echo "    </div>";
echo "  </div>";
echo "</div>";

Html::footer();
