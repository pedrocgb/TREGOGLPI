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
$back_url = $web_dir . '/front/relatorio.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['gerar_csv'])) {
    Html::redirect($back_url);
}

Session::checkCSRF($_POST);

$title = trim((string) ($_POST['titulo'] ?? 'Relatório SLA de Atribuição'));
$group_id = (int) ($_POST['groups_id'] ?? 0);
$date_from_raw = trim((string) ($_POST['date_from'] ?? ''));
$date_to_raw = trim((string) ($_POST['date_to'] ?? ''));

$tz = new DateTimeZone('America/Sao_Paulo');

$date_from = parse_date_brazil($date_from_raw . ' 00:00:00', $tz);
$date_to = parse_date_brazil($date_to_raw . ' 23:59:59', $tz);

if ($group_id <= 0 || !$date_from instanceof DateTimeImmutable || !$date_to instanceof DateTimeImmutable) {
    Session::addMessageAfterRedirect('Parâmetros inválidos para gerar o relatório.', false, ERROR);
    Html::redirect($back_url);
}

if ($date_from > $date_to) {
    Session::addMessageAfterRedirect('A data inicial não pode ser maior que a data final.', false, ERROR);
    Html::redirect($back_url);
}

$date_from_sql = $date_from->format('Y-m-d H:i:s');
$date_to_sql = $date_to->format('Y-m-d H:i:s');

$rows = PluginSlareporttregoAssignStageTracker::getReportRows($group_id, $date_from_sql, $date_to_sql);
$group_name = PluginSlareporttregoAssignStageTracker::getGroupDisplayName($group_id);
$group_name = $group_name !== '' ? $group_name : ('grupo_' . $group_id);

$filename_group = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $group_name);
if (!is_string($filename_group) || $filename_group === '') {
    $filename_group = 'grupo_' . $group_id;
}
$filename_group = strtolower((string) preg_replace('/[^a-z0-9]+/', '_', $filename_group));
$filename_group = trim($filename_group, '_');
if ($filename_group === '') {
    $filename_group = 'grupo_' . $group_id;
}

$filename = sprintf(
    'TRE-GO_relatorio_sla_%s_%s_%s.csv',
    $filename_group,
    $date_from->format('Ymd'),
    $date_to->format('Ymd')
);

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$out = fopen('php://output', 'wb');
if ($out === false) {
    exit;
}

fwrite($out, "\xEF\xBB\xBF");

fputcsv($out, ['Título', $title], ';');
fputcsv($out, ['Grupo', $group_name], ';');
fputcsv($out, ['Período', $date_from->format('d/m/Y 00:00:00') . ' até ' . $date_to->format('d/m/Y 23:59:59')], ';');
fputcsv($out, [], ';');

fputcsv(
    $out,
    [
        'ID da Etapa',
        'ID do Ticket',
        'Título do Ticket',
        'Requisitante(s)',
        'Data de Criação do Ticket',
        'Grupo',
        'Calendário do Grupo',
        'Entrada no Grupo',
        'Prazo SLA (1h útil)',
        'Primeiro Técnico Atribuído',
        'Primeira Atribuição',
        'Tempo até Atribuição (segundos úteis)',
        'Tempo até Atribuição (minutos úteis)',
        'Atribuído no Prazo',
        'Situação da Etapa',
    ],
    ';'
);

foreach ($rows as $row) {
    $calendar_id = (int) ($row['calendars_id'] ?? 0);
    $calendar_name = $calendar_id > 0
        ? PluginSlareporttregoAssignStageTracker::getCalendarDisplayName($calendar_id)
        : '';

    $assigned_on_time = $row['assigned_on_time'];
    if ($assigned_on_time === null || $assigned_on_time === '') {
        $assigned_on_time_text = 'Pendente';
    } else {
        $assigned_on_time_text = ((int) $assigned_on_time === 1) ? 'Sim' : 'Não';
    }

    $status = ((int) ($row['is_open'] ?? 0) === 1) ? 'Aberta' : 'Fechada';
    if (!empty($row['close_reason'])) {
        $status .= ' (' . (string) $row['close_reason'] . ')';
    }

    fputcsv(
        $out,
        [
            (int) ($row['id'] ?? 0),
            (int) ($row['tickets_id'] ?? 0),
            (string) ($row['ticket_name'] ?? ''),
            (string) ($row['requester_names'] ?? ''),
            format_date_br((string) ($row['ticket_date'] ?? ''), $tz),
            (string) ($row['group_name'] ?? ''),
            $calendar_name,
            format_date_br((string) ($row['stage_started_at'] ?? ''), $tz),
            format_date_br((string) ($row['stage_deadline_at'] ?? ''), $tz),
            (string) ($row['technician_name'] ?? ''),
            format_date_br((string) ($row['first_assigned_at'] ?? ''), $tz),
            (string) ($row['assignment_delay_seconds'] ?? ''),
            (string) ($row['assignment_delay_minutes'] ?? ''),
            $assigned_on_time_text,
            $status,
        ],
        ';'
    );
}

fclose($out);
exit;

function format_date_br(string $date, DateTimeZone $tz): string
{
    if ($date === '' || $date === '0000-00-00 00:00:00') {
        return '';
    }

    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $date, $tz);
    if (!$dt instanceof DateTimeImmutable) {
        return $date;
    }

    return $dt->format('d/m/Y H:i:s');
}

function parse_date_brazil(string $date, DateTimeZone $tz): ?DateTimeImmutable
{
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $date, $tz);
    if (!$dt instanceof DateTimeImmutable) {
        return null;
    }

    $errors = DateTimeImmutable::getLastErrors();
    if (
        is_array($errors)
        && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)
    ) {
        return null;
    }

    return $dt;
}
